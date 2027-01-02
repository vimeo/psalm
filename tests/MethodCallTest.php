<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Codebase\InternalCallMapHandler;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\InvalidCodeAnalysisWithIssuesTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;
use ReflectionClass;

use function array_map;
use function method_exists;

use const DIRECTORY_SEPARATOR;

final class MethodCallTest extends TestCase
{
    use InvalidCodeAnalysisWithIssuesTestTrait;
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    public function testExtendDocblockParamType(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                new SoapFault("1", "faultstring", "faultactor");',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testAMethodOfAClassWithAMissingParentIsAMissingDependencyAlsoInALoop(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                abstract class T extends \Missing\Base {}

                final class P {
                    public function __construct(public T $test) {}

                    /** @param array<string, array{strict: bool}> $choices */
                    public function loopNamed(array $choices): void {
                        $this->test->assertEquals(1, 2);

                        foreach ($choices as $q => $_answers) {
                            $this->test->assertEquals(1, 2, $q);
                        }
                    }
                }',
        );

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        // the method may come from the missing parent: what the call leaves isn't known, so the loop isn't analysed
        self::assertSame(
            ['UndefinedClass', 'MissingDependency', 'MissingDependency', 'UnanalyzedCode'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAStaticCallOfAnInaccessibleMethodStopsAlsoInALoop(): void
    {
        $this->testConfig->throw_exception = false;
        $this->project_analyzer->getCodebase()->methods->visibility_provider->registerClosure(
            'VisibilityDenied',
            static fn(): bool => false,
        );

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                class A {
                    private static function priv(): int { return 1; }
                    protected static function prot(): int { return 1; }
                }

                class VisibilityDenied {
                    public static function denied(): int { return 1; }
                }

                function f(): void {
                    $x = A::priv();
                    $y = A::prot();
                    $z = VisibilityDenied::denied();
                }

                function g(array $arr): void {
                    foreach ($arr as $_) {
                        $x = A::priv();
                        $y = A::prot();
                        $z = VisibilityDenied::denied();
                    }
                }

                final class B {
                    public function f(): void {
                        $y = A::prot();
                    }

                    public function g(array $arr): void {
                        foreach ($arr as $_) {
                            $y = A::prot();
                        }
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        // no call gives its return type, in the loop as before it
        self::assertSame(
            [
                'InaccessibleMethod:12',
                'MixedAssignment:12',
                'InaccessibleMethod:13',
                'MixedAssignment:13',
                'InaccessibleMethod:14',
                'MixedAssignment:14',
                'InaccessibleMethod:19',
                'MixedAssignment:19',
                'InaccessibleMethod:20',
                'MixedAssignment:20',
                'InaccessibleMethod:21',
                'MixedAssignment:21',
                'InaccessibleMethod:27',
                'MixedAssignment:27',
                'InaccessibleMethod:32',
                'MixedAssignment:32',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testANewOfAClassWithAnInaccessibleConstructorStopsAlsoInALoop(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /** @template T */
                final class A {
                    /** @param T $v */
                    private function __construct(public mixed $v) {}
                }

                function f(): void {
                    $a = new A(1);
                    /** @psalm-trace $a */;
                }

                function g(array $arr): void {
                    foreach ($arr as $_) {
                        $a = new A(1);
                        /** @psalm-trace $a */;
                    }
                }',
        );

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        // the arguments infer no template of the class, in the loop as before it
        self::assertSame(
            [
                'InaccessibleMethod:9',
                'Trace:10 $a: A',
                'InaccessibleMethod:15',
                'Trace:16 $a: A',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from
                    . ($issue->type === 'Trace' ? ' ' . $issue->message : ''),
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testANewOfAnAbstractClassStopsAlsoInALoop(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                abstract class A {
                    public function __construct(int $i) {}
                }

                function f(): void {
                    $a = new A();
                }

                function g(array $arr): void {
                    foreach ($arr as $_) {
                        $a = new A();
                    }
                }

                function fSuppressed(): void {
                    /** @psalm-suppress AbstractInstantiation */
                    $a = new A();
                }

                function gSuppressed(array $arr): void {
                    foreach ($arr as $_) {
                        /** @psalm-suppress AbstractInstantiation */
                        $a = new A();
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        // the constructor arguments aren't checked unless the issue is suppressed, in the loop as before it
        self::assertSame(
            [
                'AbstractInstantiation:7',
                'AbstractInstantiation:12',
                'TooFewArguments:18',
                'TooFewArguments:24',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testANewOfAnAbstractClassReportedAsInfoChecksItsArgumentsAlsoInALoop(): void
    {
        $this->testConfig->throw_exception = false;
        $this->testConfig->setCustomErrorLevel('AbstractInstantiation', Config::REPORT_INFO);
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                abstract class A {
                    public function __construct(int $i) {}
                }

                function f(): void {
                    $a = new A();
                }

                function g(array $arr): void {
                    foreach ($arr as $_) {
                        $a = new A();
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        // an issue that is only reported as info doesn't skip the arguments, in a loop as outside it
        self::assertSame(
            [
                'AbstractInstantiation:7',
                'TooFewArguments:7',
                'AbstractInstantiation:12',
                'TooFewArguments:12',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testMissingArgumentIsReportedOnceOnAnInstanceMethod(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                class A {
                    public function m(int $a, int $b): void {}
                    public static function s(int $a, int $b): void {}
                    public function __invoke(int $a, int $b): void {}
                    public function byRef(int &$a, int $b): void {}
                }
                class B {
                    public function m(int $x, int $y): void {}
                }

                function f(A $a, A|B $union): void {
                    $a->m(1);
                    A::s(1);
                    $a->m();
                    $a->m(b: 1);
                    $a(1);
                    $union->m(1);
                    $a->byRef(1);
                }',
        );

        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                '13: TooFewArguments - Too few arguments for A::m - expecting b to be passed',
                '14: TooFewArguments - Too few arguments for A::s - expecting b to be passed',
                '15: TooFewArguments - Too few arguments for A::m - expecting a to be passed',
                '15: TooFewArguments - Too few arguments for A::m - expecting b to be passed',
                '16: TooFewArguments - Too few arguments for A::m - expecting a to be passed',
                '17: TooFewArguments - Too few arguments for A::__invoke - expecting b to be passed',
                '18: TooFewArguments - Too few arguments for B::m - expecting y to be passed',
                '18: TooFewArguments - Too few arguments for A::m - expecting b to be passed',
                '19: InvalidPassByReference - Parameter 1 of A::byRef expects a variable',
                '19: TooFewArguments - Too few arguments for A::byRef - expecting b to be passed',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->line_from . ': ' . $issue->type . ' - ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testConstructorOverloadReportsBothIssuesOfTheLastDeclaredSignature(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                class Connection {
                    /**
                     * @psalm-overload (string $dsnOrHost)
                     * @psalm-overload (string $dsnOrHost, int $port)
                     */
                    public function __construct(string $dsnOrHost, ?int $port = null) {}
                }

                new Connection(3306);',
        );

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['InvalidArgument', 'TooFewArguments'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testTheIssuesOfACallWithSeveralTargetsAreReportedOncePerTarget(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    public function m(string $_s): void {}

                    public static function f(int $_i): void {}

                    /** @param-out int $out */
                    public function fill(mixed &$out): void {
                        $out = 1;
                    }
                }

                final class B {
                    public function m(string $_s): void {}

                    public static function f(?int $_i): void {}

                    public function fill(mixed $_out = null): void {}
                }

                function f(A|B $o, mixed $x): ?int {
                    (random_int(0, 1) ? A::class : B::class)::f(null);
                    $o->m($x);
                    $o->fill($out);
                    return $out;
                }',
        );

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        // an issue of one target only is reported once, one of each target names the target; a variable only some
        // targets set is undefined after the call when another one runs
        self::assertSame(
            [
                'NullArgument 22 Argument 1 of A::f cannot be null, null value provided to parameter with type int',
                'MixedArgument 23 Argument 1 of B::m cannot be mixed, expecting string',
                'MixedArgument 23 Argument 1 of A::m cannot be mixed, expecting string',
                'UndefinedVariable 24 Cannot find referenced variable $out',
                'PossiblyUndefinedVariable 25 Possibly undefined variable $out, first seen on line 24',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ' ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * Without the soap stub (the project doesn't require ext-soap), the callmap gives the signature
     */
    public function testSoapClientSetLocationOfTheCallMapBeforePhp81ReturnsNullWhenNoLocationWasSet(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $callables = InternalCallMapHandler::getCallablesFromCallMap('SoapClient::__setLocation');

        self::assertNotNull($callables);
        self::assertSame('null|string', $callables[0]->return_type?->getId());
    }

    /**
     * Only the native type of the running PHP is known: `stubs/Php84.phpstub` returns the template, but is not loaded
     * before 8.4
     */
    public function testNativeMethodOfALaterPhpVersionTakesTheReflectedNativeTypeNotTheStubOneInAGuardedBranch(): void
    {
        if (!method_exists(ReflectionClass::class, 'newLazyGhost')) {
            // Psalm reflects ReflectionClass from the running PHP, which has no such method before 8.4
            $this->markTestSkipped('ReflectionClass::newLazyGhost() exists from PHP 8.4');
        }

        $this->project_analyzer->setPhpVersion('8.2', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                function f(ReflectionClass $r): object {
                    if (PHP_VERSION_ID >= 80400) {
                        $ghost = $r->newLazyGhost(function (object $o): void {});
                        /** @psalm-check-type-exact $ghost = object */;

                        return $ghost;
                    }

                    return $r->newInstance();
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNewOfAnObjectOrAClassStringOfTheSameClassIsReportedOnce(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                class A {
                    public function __construct(array $items = []) {}
                }

                function f(mixed $c): A {
                    if (!is_a($c, A::class, true)) {
                        throw new Exception();
                    }

                    return new $c([]);
                }',
        );

        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['UnsafeInstantiation'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testMixedMethodCallOnAReceiverWithAMixedPartIsReportedOnceWithOneWording(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /**
                 * @template T
                 * @param T|object $o
                 */
                function unbounded($o): void {
                    $o->foo();
                }

                /**
                 * @template T of object
                 * @param T $o
                 */
                function bounded($o): void {
                    $o->foo();
                }

                /** @param mixed|object $o */
                function mixedOrObject($o): void {
                    $o->foo();
                }

                /**
                 * @template U
                 * @template T of U
                 * @param T|object $o
                 */
                function nested($o): void {
                    $o->foo();
                }',
        );

        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                '7: Cannot determine the type of $o when calling method foo',
                '15: Cannot determine the methods of $o (object) when calling method foo',
                '20: Cannot determine the type of $o when calling method foo',
                '29: Cannot determine the type of $o when calling method foo',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->line_from . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testMixedMethodCallOfMethodsNamedByLiteralsIsReportedOnce(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /** @param mixed $o */
                function f($o): void {
                    $m = random_int(0, 1) ? "a" : "b";
                    $o->$m();
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['MixedMethodCall'],
            array_map(
                static fn(IssueData $issue): string => $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testArgumentsThatFailAnalysisOfAMethodCallThatFindsNoMethodStillEndTheAnalysis(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /** @param mixed $m */
                function onMixed($m): void {
                    $m->foo($this->bar());
                    echo $undefined;
                }

                final class A {}

                function namedByAVariable(A $a, string $name): void {
                    $a->$name($this->bar());
                    echo $undefined;
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                '4: MixedMethodCall',
                '4: InvalidScope',
                '5: UnanalyzedCode',
                '11: InvalidScope',
                '12: UnanalyzedCode',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->line_from . ': ' . $issue->type,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testThisOutsideAnObjectStopsAlsoInALoop(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    public int $p = 0;

                    public function foo(): int {
                        return 1;
                    }

                    public function inAMethod(array $arr): int {
                        $sum = 0;
                        foreach ($arr as $_) {
                            $sum += $this->foo() + $this->p;
                        }
                        return $sum;
                    }

                    public static function fStatic(): void {
                        $x = $this;
                    }

                    public static function gStatic(array $arr): void {
                        foreach ($arr as $_) {
                            $x = $this;
                        }
                    }
                }

                function fThis(): void {
                    $x = $this;
                }

                function gThis(array $arr): void {
                    foreach ($arr as $_) {
                        $x = $this;
                    }
                }

                function gThisWhile(): void {
                    while (rand(0, 1)) {
                        $x = $this;
                    }
                }

                function gThisFor(): void {
                    for ($i = 0; $i < 3; $i++) {
                        $x = $this;
                    }
                }

                function gThisDo(): void {
                    do {
                        $x = $this;
                    } while (rand(0, 1));
                }

                function gThisMethod(array $arr): void {
                    foreach ($arr as $_) {
                        $x = $this->foo();
                    }
                }

                function gThisProperty(array $arr): void {
                    foreach ($arr as $_) {
                        $x = $this->p;
                    }
                }

                $f = static function (array $arr): void {
                    foreach ($arr as $_) {
                        $x = $this;
                    }
                };

                function fSuppressed(): void {
                    /** @psalm-suppress InvalidScope */
                    $x = $this;
                }

                function gSuppressed(array $arr): void {
                    foreach ($arr as $_) {
                        /** @psalm-suppress InvalidScope */
                        $x = $this;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        // as outside a loop, a reported issue stops the analysis of the expression: no MixedAssignment follows it
        self::assertSame(
            [
                'InvalidScope:29',
                'InvalidScope:34',
                'InvalidScope:40',
                'InvalidScope:46',
                'InvalidScope:52',
                'InvalidScope:58',
                'InvalidScope:64',
                'InvalidScope:70',
                'MixedAssignment:76',
                'MixedAssignment:82',
                'InvalidScope:18',
                'InvalidScope:23',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testAReassignmentOfThisLeavesItUnchangedAlsoInALoop(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    public function foo(): int {
                        return 1;
                    }

                    public function f(int $v): void {
                        $this = $v;
                        $this->foo();
                    }

                    public function g(array $arr, int $v): void {
                        foreach ($arr as $_) {
                            $this = $v;
                            $this->foo();
                        }
                    }

                    public function fList(int $v): void {
                        [$this] = [$v];
                        $this->foo();
                    }

                    public function gList(array $arr, int $v): void {
                        foreach ($arr as $_) {
                            [$this] = [$v];
                            $this->foo();
                        }
                    }

                    public function fBefore(int $v): void {
                        $this->bar();
                        $this = $v;
                    }

                    public function gBefore(array $arr, int $v): void {
                        foreach ($arr as $_) {
                            $this->bar();
                            $this = $v;
                        }
                    }

                    public function fSuppressed(int $v): void {
                        /** @psalm-suppress InvalidScope */
                        $this = $v;
                        $this->foo();
                    }

                    public function gSuppressed(array $arr, int $v): void {
                        foreach ($arr as $_) {
                            /** @psalm-suppress InvalidScope */
                            $this = $v;
                            $this->foo();
                        }
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        // $this is reassigned only if the issue is suppressed, in a loop as outside it
        self::assertSame(
            [
                'InvalidScope:8',
                'UnanalyzedCode:9',
                'InvalidScope:14',
                'UnanalyzedCode:15',
                'InvalidScope:20',
                'InvalidScope:26',
                'UndefinedMethod:32',
                'InvalidScope:33',
                'UndefinedMethod:38',
                'InvalidScope:39',
                'InvalidMethodCall:46',
                'InvalidMethodCall:53',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testBindingThisToSomethingElseIsReportedOnceAndLeavesItUnchanged(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    public int $p = 0;

                    public function foo(): int {
                        return 1;
                    }

                    public function reference(int $v): int {
                        $this = &$v;
                        $this->foo();
                        return $v;
                    }

                    public function catch(): void {
                        try {
                            $this->foo();
                        } catch (Exception $this) {
                            $this->foo();
                        }
                        $this->foo();
                    }

                    public function unset(): void {
                        unset($this);
                        $this->foo();
                    }

                    public function global(): void {
                        global $this;
                        $this->foo();
                    }

                    public function static(): void {
                        static $this;
                        $this->foo();
                    }

                    public function inALoop(array $arr, int $v): int {
                        foreach ($arr as $_) {
                            $this->foo();
                            $this = &$v;
                            $this->foo();
                            try {
                                $this->foo();
                            } catch (Exception $this) {
                                $this->foo();
                            }
                            $this->foo();
                            unset($this);
                            $this->foo();
                            global $this;
                            $this->foo();
                            static $this;
                            $this->foo();
                        }
                        return $v;
                    }

                    public function suppressed(int $v): void {
                        /** @psalm-suppress InvalidScope */
                        $this = &$v;
                        $this->foo();
                    }

                    public function notRebound(): void {
                        unset($this->p);
                        $a = &$this;
                        $a->foo();
                    }
                }

                function outsideAClass(int $v): void {
                    $this = &$v;
                    try {
                        echo $v;
                    } catch (Exception $this) {
                    }
                    unset($this);
                    global $this;
                    static $this;
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                '74: Cannot re-assign $this',
                '77: Cannot re-assign $this',
                '79: Cannot unset $this',
                '80: Cannot use $this as global variable',
                '81: Cannot use $this as static variable',
                '10: Cannot re-assign $this',
                '18: Cannot re-assign $this',
                '25: Cannot unset $this',
                '30: Cannot use $this as global variable',
                '35: Cannot use $this as static variable',
                '42: Cannot re-assign $this',
                '46: Cannot re-assign $this',
                '50: Cannot unset $this',
                '52: Cannot use $this as global variable',
                '54: Cannot use $this as static variable',
                '63: Cannot call method on int variable $this',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->line_from . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testTheVariablesListedWithThisAreStillUnsetOrBound(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    public function unset(int $a, int $b): void {
                        unset($a, $this, $b);
                        gettype($a);
                        gettype($b);
                    }

                    public function global(): void {
                        global $a, $this, $b;
                        gettype($a);
                        gettype($b);
                    }

                    public function static(): void {
                        static $a = 1, $this = missing(), $b = 2;
                        gettype($a);
                        gettype($b);
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                'InvalidScope:4',
                'UndefinedVariable:5',
                'UndefinedVariable:6',
                'InvalidScope:10',
                'UndefinedFunction:16',
                'InvalidScope:16',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testMethodCallsInALoopOnAClassWithAnUndefinedInterfaceReportMissingDependency(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                abstract class A implements MissingInterface {}

                final class B {
                    public A $a;

                    public function __construct(A $a) {
                        $this->a = $a;
                    }

                    /** @param list<bool> $items */
                    public function f(array $items): void {
                        foreach ($items as $strict) {
                            $this->a->foo();
                            $method = $strict ? "bar" : "baz";
                            $this->a->{$method}();
                        }
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        // what A has from the missing interface is unknown: the analysis stops at the first call, in a loop too
        self::assertSame(
            [
                'UndefinedClass:2',
                'MissingDependency:5',
                'MissingDependency:7',
                'UnanalyzedCode:8',
                'MissingDependency:14',
                'UnanalyzedCode:15',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testSelfOrParentWithoutAClassOrAParentStopsAlsoInALoop(): void
    {
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                function fSelf(): void {
                    $x = self::x();
                }

                function gSelf(array $arr): void {
                    foreach ($arr as $_) {
                        $x = self::x();
                    }
                }

                function fStatic(): void {
                    $x = static::x(...);
                }

                function gStatic(array $arr): void {
                    foreach ($arr as $_) {
                        $x = static::x(...);
                    }
                }

                function fConst(): void {
                    $x = self::C;
                }

                function gConst(array $arr): void {
                    foreach ($arr as $_) {
                        $x = self::C;
                    }
                }

                function fProperty(): void {
                    static::$p = 1;
                }

                function gProperty(array $arr): void {
                    foreach ($arr as $_) {
                        $x = self::$p;
                    }
                }

                function fSuppressed(): void {
                    /** @psalm-suppress NonStaticSelfCall */
                    $x = self::C;
                }

                function gSuppressed(array $arr): void {
                    foreach ($arr as $_) {
                        /** @psalm-suppress NonStaticSelfCall */
                        $x = self::C;
                    }
                }

                final class A {
                    public function f(): void {
                        $x = parent::x();
                    }

                    public function g(array $arr): void {
                        foreach ($arr as $_) {
                            $x = parent::x();
                        }
                    }

                    public function fConst(): void {
                        $x = parent::C;
                    }

                    public function gConst(array $arr): void {
                        foreach ($arr as $_) {
                            $x = parent::C;
                        }
                    }

                    public function fProperty(): void {
                        $x = parent::$p;
                    }

                    public function gProperty(array $arr): void {
                        foreach ($arr as $_) {
                            $x = parent::$p;
                        }
                    }
                }',
        );

        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->analyzeFile($file_path, new Context(), false);

        // as outside a loop, a reported issue stops the analysis of the expression: no MixedAssignment follows it
        self::assertSame(
            [
                'NonStaticSelfCall:3',
                'NonStaticSelfCall:8',
                'NonStaticSelfCall:13',
                'NonStaticSelfCall:18',
                'NonStaticSelfCall:23',
                'NonStaticSelfCall:28',
                'NonStaticSelfCall:33',
                'NonStaticSelfCall:38',
                'MixedAssignment:44',
                'MixedAssignment:50',
                'ParentNotFound:56',
                'ParentNotFound:61',
                'ParentNotFound:66',
                'ParentNotFound:71',
                'ParentNotFound:76',
                'ParentNotFound:81',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ':' . $issue->line_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testMethodCallMemoize(): void
    {
        $this->project_analyzer->getConfig()->memoize_method_calls = true;

        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class A {
                    function getFoo() : ?Foo {
                        return rand(0, 1) ? new Foo : null;
                    }
                }
                class Foo {
                    function getBar() : ?Bar {
                        return rand(0, 1) ? new Bar : null;
                    }
                }
                class Bar {
                    public function bat() : void {}
                };

                $a = new A();

                if ($a->getFoo()) {
                    // each impure call (rand()) may write $a, so the results before it are forgotten
                    if ($a->getFoo()->getBar()) {
                        $a->getFoo()->getBar()->bat();
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            ['PossiblyNullReference 21:39', 'PossiblyNullReference 21:49'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testPropertyMethodCallMemoize(): void
    {
        $this->project_analyzer->getConfig()->memoize_method_calls = true;

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo
                {
                    private ?string $bar;

                    public function __construct(?string $bar) {
                        $this->bar = $bar;
                    }

                    public function getBar(): ?string {
                        return $this->bar;
                    }
                }

                function doSomething(Foo $foo): string {
                    if ($foo->getBar() !== null){
                        return $foo->getBar();
                    }

                    return "hello";
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testPropertyMethodCallMutationFreeMemoize(): void
    {
        $this->project_analyzer->getConfig()->memoize_method_calls = true;

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo
                {
                    private ?string $bar;

                    public function __construct(?string $bar) {
                        $this->bar = $bar;
                    }

                    /**
                     * @psalm-mutation-free
                     */
                    public function getBar(): ?string {
                        return $this->bar;
                    }
                }

                function doSomething(Foo $foo): string {
                    if ($foo->getBar() !== null){
                        return $foo->getBar();
                    }

                    return "hello";
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUnchainedMethodCallMemoize(): void
    {
        $this->project_analyzer->getConfig()->memoize_method_calls = true;

        $this->addFile(
            'somefile.php',
            '<?php
                class SomeClass {
                    private ?int $int;

                    public function __construct() {
                        $this->int = 1;
                    }

                    final public function getInt(): ?int {
                        return $this->int;
                    }
                }

                function printInt(int $int): void {
                    echo $int;
                }

                $obj = new SomeClass();

                if ($obj->getInt() !== null) {
                    printInt($obj->getInt());
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUnchainedMutationFreeMethodCallMemoize(): void
    {
        $this->project_analyzer->getConfig()->memoize_method_calls = true;

        $this->addFile(
            'somefile.php',
            '<?php
                class SomeClass {
                    private ?int $int;

                    public function __construct() {
                        $this->int = 1;
                    }

                    /**
                     * @psalm-mutation-free
                     */
                    public function getInt(): ?int {
                        return $this->int;
                    }
                }

                function printInt(int $int): void {
                    echo $int;
                }

                $obj = new SomeClass();

                if ($obj->getInt() !== null) {
                    printInt($obj->getInt());
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMethodAssertionOnMethodCallingTheAssertingMethodMemoize(): void
    {
        $this->project_analyzer->getConfig()->memoize_method_calls = true;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Foo { public function bar(): void {} }

                final class Box {
                    private ?Foo $foo = null;

                    /** @psalm-assert-if-true Foo $this->get() */
                    public function has(): bool { return $this->foo !== null; }

                    public function get(): ?Foo { return $this->has() ? $this->foo : null; }
                }

                $box = new Box();
                if ($box->has()) {
                    $box->get()->bar();
                    $box->get()->bar();
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMethodAssertionOnIteratorCurrentCallingValidMemoize(): void
    {
        $this->project_analyzer->getConfig()->memoize_method_calls = true;

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo { public function bar(): void {} }

                /** @implements Iterator<int, Foo> */
                class FooIterator implements Iterator {
                    /** @var list<Foo> */
                    private array $items;
                    private int $position = 0;

                    public function __construct(Foo ...$items) {
                        $this->items = array_values($items);
                    }

                    public function current(): ?Foo {
                        return $this->valid() ? $this->items[$this->position] : null;
                    }

                    public function next(): void {
                        $this->position++;
                    }

                    public function key(): int {
                        return $this->position;
                    }

                    /**
                     * @psalm-assert-if-true Foo $this->current()
                     * @psalm-assert-if-false null $this->current()
                     */
                    public function valid(): bool {
                        return $this->position < count($this->items);
                    }

                    public function rewind(): void {
                        $this->position = 0;
                    }
                }

                $iterator = new FooIterator(new Foo(), new Foo());

                if ($iterator->valid()) {
                    $iterator->current()->bar();
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMemoizedResultForgottenBeforeTheCallMemoize(): void
    {
        $this->project_analyzer->getConfig()->memoize_method_calls = true;

        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class Foo { public function bar(): void {} }

                final class Box {
                    private ?Foo $foo = null;
                    private ?Foo $other = null;

                    /** @psalm-assert-if-true Foo $this->get() */
                    public function has(): bool { return $this->foo !== null; }

                    public function get(): ?Foo { return $this->has() ? $this->foo : null; }

                    /** @psalm-assert-if-true Foo $this->other() */
                    public function hasOther(): bool { return $this->other !== null; }

                    public function other(): ?Foo { return $this->hasOther() ? $this->other : null; }

                    public function reset(): void { $this->foo = null; }
                }

                function resetThenGet(Box $box): void {
                    if ($box->has()) {
                        $box->reset();
                        $box->get()->bar();
                    }
                }

                function getThenOther(Box $box): void {
                    if ($box->has() && $box->hasOther()) {
                        $box->get()->bar();
                        $box->other()->bar();
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                'PossiblyNullReference 24:38',
                'PossiblyNullReference 31:40',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testMemoizedResultOfMutableMethodForgottenAfterCallWritingTheReceiverMemoize(): void
    {
        $this->project_analyzer->getConfig()->memoize_method_calls = true;

        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                class User {
                    private ?string $email = null;
                    private string $name = "";
                    public function getEmail(): ?string { return $this->email; }
                    public function getName(): string { return $this->name; }
                    public function setEmail(?string $email): void { $this->email = $email; }
                }

                class Queue {
                    /** @var list<string> */
                    private array $items = [];
                    public function pop(): ?string { return array_pop($this->items); }
                }

                function takesString(string $s): void {}

                function clearEmail(User $user): void {
                    $user->setEmail(null);
                }

                function setterBetween(User $user): void {
                    if ($user->getEmail() !== null) {
                        $user->setEmail(null);
                        takesString($user->getEmail());
                    }
                }

                function functionBetween(User $user): void {
                    if ($user->getEmail() !== null) {
                        clearEmail($user);
                        takesString($user->getEmail());
                    }
                }

                function getterBetween(User $user): void {
                    if ($user->getEmail() !== null) {
                        echo $user->getName();
                        takesString($user->getEmail());
                    }
                }

                function popTwice(Queue $queue): void {
                    if ($queue->pop() !== null) {
                        takesString($queue->pop());
                    }
                }

                class Account {
                    private ?User $owner = null;
                    public function getOwner(): ?User { return $this->owner; }
                }

                function chain(Account $account): void {
                    if ($account->getOwner() !== null && $account->getOwner()->getEmail() !== null) {
                        takesString($account->getOwner()->getEmail());
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                'PossiblyNullArgument 25:37',
                'PossiblyNullArgument 32:37',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testNullsafeOnReceiverCallingAMethodThatWritesTheObjectEvaluatesItOnceMemoize(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->project_analyzer->getConfig()->memoize_method_calls = true;

        $this->addFile(
            'somefile.php',
            '<?php
                final class C { public function m(int $x): int { return $x; } }

                final class B {
                    public C $c;
                    public int $n = 0;
                    public function __construct() { $this->c = new C(); }
                    public function is(): bool { return true; }
                }

                final class A {
                    public ?B $b = null;
                    public int $k = 0;
                    /** @var array<int, ?B> */
                    public array $items = [];

                    public function reload(): static {
                        $this->b = rand(0, 1) ? new B() : null;
                        $this->k = rand(0, 1);
                        return $this;
                    }

                    /** @return 0 */
                    public function reloadKey(): int {
                        $this->items = [rand(0, 1) ? new B() : null];
                        return 0;
                    }
                }

                final class Shared {
                    public static Shared $instance;
                    public static ?Shared $other = null;
                    public ?B $b = null;

                    /** @psalm-capabilities read-props|read-globals|write-globals */
                    public function swap(): static {
                        self::$instance = self::$other ?? $this;
                        return $this;
                    }
                }

                final class Invokable {
                    public ?B $b = null;
                    public function __invoke(): static { return $this; }
                }

                final class Holder {
                    private ?A $a = null;
                    public function getA(): ?A { return $this->a; }
                }

                function viaMethodCall(A $a): ?bool {
                    return $a->reload()->b?->is();
                }

                function viaPropertyFetch(A $a): ?int {
                    return $a->reload()->b?->n;
                }

                function viaShortCircuitedCall(A $a, int $x): ?int {
                    return $a->reload()->b?->c->m($x);
                }

                /** @param array<int, ?B> $items */
                function viaItem(A $a, array $items): ?bool {
                    return $items[$a->reload()->k]?->is();
                }

                function viaOffsetCall(A $a): ?bool {
                    return $a->items[$a->reloadKey()]?->is();
                }

                function afterTheSameChainWasChecked(A $a): ?bool {
                    if ($a->reload()->b !== null) {
                        return $a->reload()->b?->is();
                    }

                    return null;
                }

                function viaStaticPropertyTheCallWrites(): ?bool {
                    return Shared::$instance->swap()->b?->is();
                }

                /** @param Invokable|Closure():Invokable $x */
                function viaUnionWithAClosure(Invokable|Closure $x): ?bool {
                    return $x->__invoke()->b?->is();
                }

                function afterANarrowedGetter(Holder $h, int $x): ?int {
                    if ($h->getA() !== null) {
                        return $h->getA()->reload()->b?->c->m($x);
                    }

                    return null;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNullsafeOnReceiverCallingAMethodThatWritesTheObjectStillReportsMemoize(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->project_analyzer->getConfig()->memoize_method_calls = true;

        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class C { public function m(int $x): int { return $x; } }

                final class B {
                    public C $c;
                    public ?C $next = null;
                    public function __construct() { $this->c = new C(); }
                }

                final class A {
                    public ?B $b = null;

                    public function reload(): static {
                        $this->b = rand(0, 1) ? new B() : null;
                        return $this;
                    }
                }

                function callOnANullableLinkAfterTheReceiver(A $a): ?int {
                    return $a->reload()->b?->next->m(1);
                }

                function assignedInTheArgumentOfALaterCall(A $a): void {
                    $a->reload()->b?->c->m($x = 1);
                    echo $x;
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                'PossiblyNullReference 20:52',
                'PossiblyUndefinedVariable 25:26',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testNullsafeOnReceiverCallingAGetterKeepsWhatIsKnownOfItMemoize(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->project_analyzer->getConfig()->memoize_method_calls = true;

        $this->addFile(
            'somefile.php',
            '<?php
                final class C { public function m(int $x): int { return $x; } }

                final class B {
                    public C $c;
                    public ?C $mc = null;
                    public int $n = 0;
                    public function __construct() { $this->c = new C(); }

                    /** @psalm-assert-if-true !null $this->mc */
                    public function hasMc(): bool { return $this->mc !== null; }
                }

                final class A {
                    public ?B $b = null;
                    public function holder(): static { return $this; }
                }

                function readsTheReceiverAgain(A $a): ?int {
                    return $a->holder()->b?->c->m($a->holder()->b->n);
                }

                function assertsOnTheReceiver(A $a): int {
                    if ($a->holder()->b?->hasMc()) {
                        return $a->holder()->b->mc->m(1);
                    }

                    return 0;
                }

                function readsTheReceiverBefore(A $a): ?int {
                    echo (int) $a->holder()->b?->n;

                    return $a->holder()->b?->c->m($a->holder()->b->n);
                }

                final class Initialized {
                    public ?B $b = null;
                    public ?int $n;
                    public int $m;

                    public function holder(): static { return $this; }

                    public function __construct() {
                        $this->n = $this->holder()->b?->c->m($this->holder()->b->n);
                        $this->init();
                    }

                    private function init(): void {
                        if ($this->holder()->b?->hasMc()) {
                            $this->m = $this->holder()->b->mc->m(1);
                        } else {
                            $this->m = 0;
                        }
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testOffsetAfterTwoNullsafeOperatorsOnMemoizedCalls(): void
    {
        Config::getInstance()->memoize_method_calls = true;
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                final class Row {
                    /** @var array<string, Row> */
                    public array $rows = [];
                    private ?Row $next = null;

                    public function next(): ?Row {
                        return $this->next;
                    }

                    public function find(string $k): ?Row {
                        return $this->rows[$k] ?? null;
                    }
                }

                function offset(Row $row, string $k): ?Row {
                    return $row->next()?->next()?->rows[strtolower($k)];
                }

                function argument(Row $row, string $k): ?Row {
                    return $row->next()?->next()?->find(strtolower($k));
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNullsafeOnReceiverCallingAMemoizableMethodKeepsWhatIsKnownOfIt(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $this->addFile(
            'somefile.php',
            '<?php
                final class C { public function m(int $x): int { return $x; } }

                /** @psalm-immutable */
                final class B {
                    public function __construct(public ?C $mc) {}

                    /** @psalm-assert-if-true !null $this->mc */
                    public function hasMc(): bool { return $this->mc !== null; }
                }

                final class Holder {
                    public ?B $b = null;

                    /** @psalm-capabilities read-props */
                    public function holder(): self { return $this; }
                }

                /** @psalm-immutable */
                final class Box {
                    public function __construct(public ?B $b) {}
                }

                /** @psalm-pure */
                function make(int $x): Box { return new Box($x > 0 ? new B(null) : null); }

                function viaAGetterThatReadsProperties(Holder $h): int {
                    if ($h->holder()->b?->hasMc()) {
                        return $h->holder()->b->mc->m(1);
                    }

                    return 0;
                }

                function viaAPureFunction(): int {
                    if (make(1)->b?->hasMc()) {
                        return make(1)->b->mc->m(1);
                    }

                    return 0;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testMessagesNameTheMethodOfAMemoizedCallAsItIsWritten(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                /** @psalm-immutable */
                final class A {
                    public ?A $next = null;
                    public int $count = 0;
                    public static int $total = 0;

                    public function getNext(): ?A { return null; }
                    public function getNextOf(int $i): ?A { return null; }
                    public function getSelf(): A { return $this; }
                    public function getString(): string { return ""; }
                    public function getText(int $i): string { return ""; }
                    /** @psalm-assert !null $this->getNext() */
                    public function assertNext(): void {}
                    public function getInt(int $i): int { return $i; }
                    /** @return mixed */
                    public function getMixed() { return null; }
                    public function getArray(): array { return []; }
                }

                function f(A $a, array $array): void {
                    $a->getNext()->count;
                    $a->getNextOf(1)->count;
                    $a->getSelf()->getNext()->count;
                    $a->getSelf()?->getNext()->count;
                    $a->getMixed()->do();
                    $a->getString()->do();
                    $a->getArray()["a"]["b"];
                    $array[$a->getMixed()];
                    [$b] = $a->getMixed();
                    [$c] = $a->getString();
                    [$d] = $a->getNext();
                    $a->getNext()::$total;
                }

                function g(A $a): void {
                    if ($a->getInt(1) === "a") {}
                }

                function h(A $a): void {
                    if ($a->getSelf()->count) {
                        if (!$a->getSelf()->count) {}
                    }
                }

                function i(A $a): void {
                    if ($a->getSelf()->count) {
                        if ($a->getSelf()->count) {}
                    }
                }

                function j(A $a): void {
                    while (rand(0, 1)) {
                        $a->getNext()::$total;
                    }
                }

                function k(A $a): void {
                    if ($a->getNext()) {
                        if (!$a->getNext()) {}
                    }
                }

                function l(A $a, A $other, array $array): void {
                    $other->GETNEXT();
                    $a->GetSelf()->getSelf()->getNext()->count;
                    $array["->getnext()"]["a"];
                }

                function m(A $a): void {
                    if ($a->getText(1) === "it\'s" || $a->getSelf()->count) {
                        if ($a->getText(1) !== "it\'s" && !$a->getSelf()->count) {}
                    }
                }

                function n(A $asserted): void {
                    $asserted->assertNext();
                    $asserted->assertNext();
                }

                final class S { public static ?A $b = null; }

                function o(A $b): void {
                    $b->GETNEXT();
                    if (S::$b) {
                        S::$b->getNext()->count;
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                '22: PossiblyNullPropertyFetch: Cannot get property on possibly null variable'
                    . ' $a->getNext() of type A|null',
                '23: PossiblyNullPropertyFetch: Cannot get property on possibly null variable'
                    . ' $a->getNextOf(1) of type A|null',
                '24: PossiblyNullPropertyFetch: Cannot get property on possibly null variable'
                    . ' $a->getSelf()->getNext() of type A|null',
                '25: TypeDoesNotContainNull: A does not contain null',
                '25: RedundantCondition: Type A for $a->getSelf() is never null',
                '25: PossiblyNullPropertyFetch: Cannot get property on possibly null variable'
                    . ' $a->getSelf()?->getNext() of type A|null',
                '26: MixedMethodCall: Cannot determine the type of $a->getMixed() when calling method do',
                '27: InvalidMethodCall: Cannot call method on string variable $a->getString()',
                '28: MixedArrayAccess: Cannot access array value on mixed variable $a->getArray()[\'a\']',
                '29: MixedArrayOffset: Cannot access value on variable $array using mixed offset'
                    . ' $a->getMixed()',
                '30: MixedAssignment: Unable to determine the type of this assignment',
                '30: MixedArrayAccess: Cannot access array value on mixed variable $a->getMixed()',
                '31: InvalidArrayOffset: Cannot destructure non-array of type string',
                '31: InvalidArrayAccess: Cannot access array value on non-array variable $a->getString()'
                    . ' of type string',
                '32: InvalidArrayOffset: Cannot destructure non-array of type A|null',
                '32: InvalidArrayAccess: Cannot access array value on non-array variable $a->getNext()'
                    . ' of type A',
                '32: PossiblyNullArrayAccess: Cannot access array value on null variable $a->getNext()',
                '33: PossiblyNullPropertyFetch: Cannot get property on possibly null variable'
                    . ' $a->getNext() of type A|null',
                '37: TypeDoesNotContainType: \'a\' cannot be identical to int',
                '37: TypeDoesNotContainType: Type int for $a->getInt(1) is never \'a\'',
                '42: ParadoxicalCondition: Condition (!$a->getSelf()->count) contradicts a'
                    . ' previously-established condition ($a->getSelf()->count)',
                '48: RedundantCondition: $a->getSelf()->count has already been asserted',
                '54: PossiblyNullPropertyFetch: Cannot get property on possibly null variable'
                    . ' $a->getNext() of type A|null',
                '60: TypeDoesNotContainType: Type A for $a->getNext() is never falsy',
                '66: PossiblyNullPropertyFetch: Cannot get property on possibly null variable'
                    . ' $a->GetSelf()->getSelf()->getNext() of type A|null',
                '67: MixedArrayAccess: Cannot access array value on mixed variable $array[\'->getnext()\']',
                '72: ParadoxicalCondition: Condition ((!$a->getSelf()->count) && ($a->getText(1) is not'
                    . ' string(it\'s))) contradicts a previously-established condition'
                    . ' (($a->getSelf()->count) || ($a->getText(1) is string(it\'s)))',
                '78: RedundantConditionGivenDocblockType: Docblock-defined type A for'
                    . ' $asserted->getNext() is never null',
                '86: PossiblyNullPropertyFetch: Cannot get property on possibly null variable'
                    . ' S::$b->getNext() of type A|null',
            ],
            array_map(
                static fn(IssueData $issue): string =>
                    $issue->line_from . ': ' . $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testMessagesNameTheMethodOfACallAsItIsWrittenMemoize(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->testConfig->throw_exception = false;
        $this->testConfig->memoize_method_calls = true;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                final class A {
                    /** @var array{a?: int} */
                    public array $shape = [];
                    public int $count = 0;
                    public int $total = 0;

                    public function getSelf(): A { return $this; }
                }

                function f(A $a): void {
                    $a->getSelf();
                    $a->getSelf()->shape["a"];
                }

                function g(A $a): void {
                    $a->getSelf();
                    $b = &$a->getSelf()->shape["a"];
                }

                function h(A $a): void {
                    $a->getSelf();
                    $b = &$a->getSelf()->count;
                    $b = "";
                }

                /** @param "count"|"total" $name */
                function i(A $a, string $name): void {
                    $a->getSelf();
                    $a->getSelf()->{$name} = "";
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                '13: PossiblyUndefinedArrayOffset: Possibly undefined array key $a->getSelf()->shape[\'a\'] on array{a?: int}',
                '18: PossiblyInvalidPropertyAssignmentValue: Binding a reference to $a->getSelf()->shape[\'a\'] creates it'
                    . ' as null when it is not set, but it is declared as int',
                '24: ReferenceConstraintViolation: Variable $b is limited to values of type int because it is a reference to'
                    . ' $a->getSelf()->count, \'\' type found',
                '30: InvalidPropertyAssignmentValue: $a->getSelf()->{$name} with declared type \'int\' cannot be assigned'
                    . ' type \'\'\'\'',
            ],
            array_map(
                static fn(IssueData $issue): string =>
                    $issue->line_from . ': ' . $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    public function testMessagesOfANullsafeOnACallNameTheCodeOfTheReceiver(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->testConfig->throw_exception = false;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                enum E: string { case A = "a"; }

                final class A {
                    public ?A $next = null;

                    /** @psalm-assert int $this->next */
                    public function assertInt(): void {}
                }

                function getA(int ...$args): A { return new A; }

                function getNullableA(): ?A { return null; }

                /** @return mixed */
                function getMixed() { return 1; }

                function getString(): ?string { return null; }

                /** @return A|int|null */
                function getAOrInt() { return null; }

                function f(): void {
                    E::tryFrom("zzz")?->name;
                    getA(
                        1,
                        2,
                    )?->next;
                    getMixed()?->next();
                    getString()?->next;
                    getString()?->next();
                    getAOrInt()?->next;
                    getAOrInt()?->assertInt();
                    getA()?->next?->next->next;
                    getNullableA()?->assertInt();
                    ($a = getNullableA())?->assertInt();
                    getMixed()?->next?->next;
                }',
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                'TypeDoesNotContainType: Type null for E::tryFrom("zzz") is always null, so its negation can never be'
                    . ' true',
                'MixedPropertyFetch: Cannot fetch property on empty var E::tryFrom("zzz")',
                'TypeDoesNotContainNull: A does not contain null',
                'RedundantCondition: Type A for getA(1, 2) is never null',
                'MixedMethodCall: Cannot determine the type of getMixed() when calling method next',
                'InvalidPropertyFetch: Cannot fetch property on non-object getString() of type string',
                'InvalidMethodCall: Cannot call method on string variable getString()',
                'PossiblyInvalidPropertyFetch: Cannot fetch property on possible non-object getAOrInt() of type int',
                'PossiblyInvalidMethodCall: Cannot call method on possible int variable getAOrInt()',
                'TypeDoesNotContainNull: A does not contain null',
                'RedundantCondition: Type A for getA() is never null',
                'PossiblyNullPropertyFetch: Cannot get property on possibly null variable getA()?->next?->next of type'
                    . ' A|null',
                'TypeDoesNotContainType: Type A|null for getNullableA()->next is never int',
                'TypeDoesNotContainType: Type A|null for ($a = getNullableA())->next is never int',
                'MixedPropertyFetch: Cannot fetch property on mixed var getMixed()',
                'MixedPropertyFetch: Cannot fetch property on mixed var getMixed()?->next',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            'overloadReturningAGlobalClassAnImportShadows' => [
                'code' => '<?php
                    namespace Vendor\I18n {
                        final class DateTime {}
                    }

                    namespace App {
                        use Vendor\I18n\DateTime;

                        final class Clock {
                            /**
                             * @psalm-overload (int $value): \DateTime
                             * @psalm-overload (string $value): DateTime
                             */
                            public function at(int|string $value): \DateTime|DateTime {
                                if (is_int($value)) {
                                    return (new \DateTime())->setTimestamp($value);
                                }

                                return new DateTime();
                            }
                        }

                        $clock = new Clock();
                        $native = $clock->at(1700000000);
                        $imported = $clock->at("now");
                    }',
                'assertions' => [
                    '$native===' => 'DateTime',
                    '$imported===' => 'Vendor\I18n\DateTime',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'argumentsOfACallWithSeveralTargetsAreEvaluatedOnce' => [
                'code' => '<?php
                    final class A {
                        public static function f(int $i): void {}
                        public function g(int $i): void {}
                    }

                    final class B {
                        public static function f(int $i): void {}
                        public function g(int $i): void {}
                    }

                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}
                        public function m(int $_x): void {}
                    }

                    $items = [1];
                    (random_int(0, 1) ? A::class : B::class)::f(array_pop($items));

                    $other_items = [1];
                    (random_int(0, 1) ? new A() : new B())->g(array_pop($other_items));

                    $box = random_int(0, 1) ? new Box(1) : new Box("a");
                    $i = 0;
                    $box->m(++$i);',
                'assertions' => [
                    '$i===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],

            'nullsafeResultIsNotNullWhereItsReceiverIsNot' => [
                'code' => '<?php
                    final class Foo {
                        public ?Foo $next = null;
                        public string $name = "n";

                        public function start(): string {
                            return "test";
                        }

                        public function maybe(): ?string {
                            return null;
                        }

                        public function cancel(string $id): void {
                            echo $id;
                        }
                    }

                    function f(?Foo $foo): void {
                        $id = $foo?->start();
                        $foo?->cancel($id);

                        $name = $foo?->name;
                        $foo?->cancel($name);

                        if ($foo !== null) {
                            echo strlen($id);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aVariableAssignedByAnArgumentOfACallWithAMissingMethodIsKnownAfterIt' => [
                'code' => '<?php
                    interface Entity {}

                    function nullable(?Entity $o): void {
                        $o->getTranslation($v = 1);
                        /** @psalm-check-type-exact $v = 1 */
                    }

                    function falsable(Entity|false $o): void {
                        $o->getTranslation($v = 1);
                        /** @psalm-check-type-exact $v = 1 */
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedInterfaceMethod', 'PossiblyNullReference', 'PossiblyFalseReference'],
                'php_version' => '8.0',
            ],
            'aPropertyReadByAnArgumentOfACallWithAMissingMethodIsRememberedAfterIt' => [
                'code' => '<?php
                    interface Entity {}

                    final class Item {
                        public ?string $langcode = null;
                    }

                    function f(?Entity $entity, Item $item): void {
                        $entity->getTranslation($item->langcode);
                        /** @psalm-check-type-exact $item->langcode = null|string */
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedInterfaceMethod', 'PossiblyNullReference'],
                'php_version' => '8.0',
            ],
            'aVariableAssignedByAnArgumentOfACallOnATemplateOrAnObjectIsKnownAfterIt' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param T|object $r
                     */
                    function f(mixed $r): void {
                        $r->foo($x = 1);
                        /** @psalm-check-type-exact $x = 1 */
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall'],
                'php_version' => '8.0',
            ],
            'aPropertyOnlyOneTargetOfACallAssignsIsNotRememberedForTheOthers' => [
                'code' => '<?php
                    final class Handler {}

                    final class View {
                        public ?Handler $handler = null;

                        public function setDisplay(): void {
                            $this->handler = new Handler();
                        }
                    }

                    /** @var View|mixed $view */
                    $view = null;
                    $view->setDisplay();
                    $handler = $view->handler;',
                'assertions' => [
                    '$handler===' => 'Handler|mixed|null',
                ],
                'ignored_issues' => ['MixedAssignment', 'MixedMethodCall', 'MixedPropertyFetch'],
                'php_version' => '8.0',
            ],
            'aVariableOfAUnionWithMixedStaysSoAfterACallWithSeveralTargets' => [
                'code' => '<?php
                    /** @var ArrayAccess|array<array-key, mixed>|mixed $data */
                    $data = null;
                    /** @var mixed $raw */
                    $raw = null;
                    $key = random_int(0, 1) ? "a" : $raw;
                    $is_set = isset($data[$key]);',
                'assertions' => [
                    '$key===' => '\'a\'|mixed',
                ],
                'ignored_issues' => ['MixedArrayOffset', 'MixedArrayTypeCoercion', 'MixedAssignment'],
            ],
            'aByReferenceArgumentHoldsWhatAnyTypeOfATemplateBoundLeavesInIt' => [
                'code' => '<?php
                    interface Named {}

                    final class A implements Named {
                        /** @param-out int $out */
                        public function fill(mixed &$out): void {
                            $out = 1;
                        }
                    }

                    final class B implements Named {
                        /** @param-out string $out */
                        public function fill(mixed &$out): void {
                            $out = "";
                        }
                    }

                    /**
                     * @template T of A|B
                     * @param T $t
                     * @param Named&T $u
                     */
                    function f($t, $u): void {
                        $x = null;
                        $t->fill($x);
                        /** @psalm-check-type-exact $x = int|string */;
                        $y = null;
                        $u->fill($y);
                        /** @psalm-check-type-exact $y = int|string */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aReferenceStaysBoundAfterACallWithSeveralTargets' => [
                'code' => '<?php
                    final class A {
                        public function m(): void {}
                        public static function s(): void {}
                    }

                    final class B {
                        public function m(): void {}
                        public static function s(): void {}
                    }

                    interface I {
                        public function n(mixed $x): void;
                    }

                    interface J {
                        public function n(mixed $x): void;
                    }

                    final class IJ implements I, J {
                        public function n(mixed $x): void {}
                    }

                    $info = [];
                    $a = &$info["a"];
                    (random_int(0, 1) ? new A() : new B())->m();
                    $a = 5;

                    $static_info = [];
                    $s = &$static_info["a"];
                    (random_int(0, 1) ? A::class : B::class)::s();
                    $s = 5;

                    /** @var I&J */
                    $ij = new IJ();
                    $member_info = [];
                    $m = &$member_info["a"];
                    $ij->n($b = 1);
                    $m = 5;',
                'assertions' => [
                    '$info===' => 'array{a: 5}',
                    '$static_info===' => 'array{a: 5}',
                    '$member_info===' => 'array{a: 5}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aByReferenceArgumentTypedDifferentlyByTwoTargetsHoldsTheTypeOfEither' => [
                'code' => '<?php
                    final class A {
                        /** @param-out int $out */
                        public function m(mixed &$out): void {
                            $out = 1;
                        }

                        /** @param-out int $out */
                        public static function f(mixed &$out): void {
                            $out = 1;
                        }
                    }

                    final class B {
                        /** @param-out string $out */
                        public function m(mixed &$out): void {
                            $out = "s";
                        }

                        /** @param-out string $out */
                        public static function f(mixed &$out): void {
                            $out = "s";
                        }
                    }

                    (random_int(0, 1) ? new A() : new B())->m($out);
                    (random_int(0, 1) ? A::class : B::class)::f($static_out);',
                'assertions' => [
                    '$out===' => 'int|string',
                    '$static_out===' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'aVariablePassedByReferenceToTwoTargetsIsLimitedToWhatEitherAllows' => [
                'code' => '<?php
                    final class A {
                        public int $kept = 0;

                        public function m(int &$x): void {
                            $this->kept = &$x;
                        }
                    }

                    final class B {
                        public int|string $kept = 0;

                        public function m(int|string &$x): void {
                            $this->kept = &$x;
                        }
                    }

                    function aFirst(A|B $o): string {
                        $x = 1;
                        $o->m($x);
                        $x = "b";
                        return $x;
                    }

                    function bFirst(B|A $o): string {
                        $x = 1;
                        $o->m($x);
                        $x = "b";
                        return $x;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'callOnAnIntersectionInAConstructorInitializesWhatTheCalleeDoes' => [
                'code' => '<?php
                    interface Resets {
                        public function init(): void;
                    }

                    class A {
                        private int $x;

                        public function __construct() {
                            assert($this instanceof Resets);
                            $this->init();
                        }

                        final public function init(): void {
                            $this->x = 1;
                        }

                        public function x(): int {
                            return $this->x;
                        }
                    }',
            ],
            'aVariableOnlySomeTargetsOfACallAssertKeepsItsType' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert !null $x */
                        public function check(mixed $x): void {}
                    }

                    final class B {
                        public function check(mixed $x): void {}
                    }

                    /** @var mixed $raw */
                    $raw = null;
                    $x = random_int(0, 1) ? "a" : (random_int(0, 1) ? null : $raw);
                    (random_int(0, 1) ? new A() : new B())->check($x);',
                'assertions' => [
                    '$x===' => '\'a\'|mixed|null',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.0',
            ],
            'assertIfTrueOfACallWithSeveralTargetsNarrowsOnlyWhenEveryTargetAssertsIt' => [
                'code' => '<?php
                    final class A {
                        /** @psalm-assert-if-true int $x */
                        public function check(mixed $x): bool {
                            return is_int($x);
                        }
                    }

                    final class B {
                        /** @psalm-assert-if-true int $x */
                        public function check(mixed $x): bool {
                            return is_int($x);
                        }
                    }

                    final class C {
                        public function check(mixed $x): bool {
                            return is_int($x);
                        }
                    }

                    function every(A|B $t, int|string $x): void {
                        if ($t->check($x)) {
                            /** @psalm-check-type-exact $x = int */;
                        }
                    }

                    function some(A|C $t, int|string $x): void {
                        if ($t->check($x)) {
                            /** @psalm-check-type-exact $x = int|string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'argumentsOfACallOnAnIntersectionAreEvaluatedOnce' => [ // #13024
                'code' => '<?php
                    final class D {}

                    class A {
                        public function foo(?D $d, int $i = 0): void {}
                    }

                    interface B {
                        public function bar(?D $d): void;
                    }

                    interface C {
                        public function foo(?D $d, int $i = 0): void;
                    }

                    /** @psalm-no-seal-methods */
                    class M {
                        public function __call(string $name, array $args): mixed {
                            return 1;
                        }
                    }

                    /** @param A&B $o */
                    function onlyTheFirstMemberHasIt(object $o, ?D $d): void {
                        $o->foo($d ?? throw new LogicException());
                    }

                    /** @param A&B $o */
                    function onlyTheSecondMemberHasIt(object $o, ?D $d): void {
                        $o->bar($d ?? throw new LogicException());
                    }

                    /** @param A&C $o */
                    function bothHaveIt(object $o, ?D $d): void {
                        $o->foo($d ?? throw new LogicException());
                    }

                    /** @param M&B $o */
                    function magicAndDeclared(object $o, ?D $d): void {
                        $o->bar($d ?? throw new LogicException());
                    }

                    function narrowedByIsCallable(M $o, ?D $d): void {
                        if (is_callable([$o, "x"])) {
                            $o->x($d ?? throw new LogicException());
                        }
                    }

                    /** @var A&C $o */
                    $o = new A();
                    $i = 0;
                    $o->foo(null, ++$i);
                    $o->foo($assigned = null);',
                'assertions' => [
                    '$i===' => '1',
                    '$assigned===' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'byRefArgumentOfATargetThatNeverReturnsDoesNotWidenTheOthers' => [
                'code' => '<?php
                    final class Writes {
                        /** @param-out int $x */
                        public function f(mixed &$x): void {
                            $x = 1;
                        }

                        /** @param-out int $x */
                        public static function s(mixed &$x): void {
                            $x = 1;
                        }
                    }

                    final class Fails {
                        /** @param-out string $x */
                        public function f(mixed &$x): never {
                            throw new LogicException();
                        }

                        /** @param-out string $x */
                        public static function s(mixed &$x): never {
                            throw new LogicException();
                        }
                    }

                    $o = random_int(0, 1) ? new Writes() : new Fails();
                    $o->f($v);

                    $class = random_int(0, 1) ? Writes::class : Fails::class;
                    $class::s($w);',
                'assertions' => [
                    '$v===' => 'int',
                    '$w===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'methodCallOnAnObjectShapeIntersectedWithAClassResolvesOnTheClass' => [
                'code' => '<?php
                    class Card
                    {
                        public function brand(): string { return "visa"; }
                    }

                    /** @param object{last4: string}&Card $shapeFirst */
                    function shapeFirst(object $shapeFirst): string {
                        return $shapeFirst->brand();
                    }

                    /** @param Card&object{last4: string} $classFirst */
                    function classFirst(object $classFirst): string {
                        return $classFirst->brand();
                    }',
            ],
            'resultOfSeveralNullsafeLinksIsNotNullWhereNoneOfTheirReceiversIs' => [
                'code' => '<?php
                    final class Foo {
                        public ?Foo $next = null;

                        public function start(): string {
                            return "test";
                        }

                        public function cancel(string $id): void {
                            echo $id;
                        }
                    }

                    function f(?Foo $foo): void {
                        $id = $foo?->next?->start();
                        $foo?->next?->cancel($id);

                        $deep = $foo?->next?->next?->start();
                        if ($foo !== null && $foo->next !== null && $foo->next->next !== null) {
                            echo strlen($deep);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodCallOnAnObjectShapeIntersectedWithTwoInterfacesFindsTheSecondOne' => [
                'code' => '<?php
                    interface I1 { public function one(): int; }
                    interface I2 { public function two(): string; }

                    /** @param object{a: int}&I1&I2 $o */
                    function f(object $o): string {
                        return $o->two();
                    }',
            ],
            'methodCallOnAnObjectShapeIntersectedWithAClassKeepsTheShapeOfTheReceiver' => [
                'code' => '<?php
                    interface A {
                        /** @psalm-this-out static */
                        public function touch(): void;
                        /** @psalm-if-this-is A&object{p: int} */
                        public function checked(): void;
                    }

                    /** @param object{p: int}&A $o */
                    function guarded(object $o): void {
                        if (method_exists($o, "extra")) {
                            $o->extra();
                        }
                        if (method_exists($o, "checked")) {
                            $o->checked();
                        }
                    }

                    /** @param object{p: int}&A $o */
                    function bindsStatic(object $o): int {
                        $o->touch();
                        return $o->p;
                    }',
            ],
            'classKeywordsWhateverTheirCase' => [
                'code' => '<?php
                    class A {
                        public static function m(): string {
                            return (string) rand(0, 1);
                        }
                    }

                    final class B extends A {
                        /** @return "b" */
                        public static function m(): string {
                            return "b";
                        }

                        public static function viaParent(): string {
                            return PARENT::m();
                        }

                        public static function make(): Self {
                            return new Self();
                        }

                        public static function makeStatic(): B {
                            return new STATIC();
                        }
                    }

                    $a = B::viaParent();
                    $b = B::make();
                    $c = B::makeStatic();',
                'assertions' => [
                    '$a===' => 'string',
                    '$b===' => 'B',
                    '$c===' => 'B',
                ],
            ],
            'staticMethodOfAnUnboundedTemplateNarrowedToAClass' => [
                'code' => '<?php
                    final class Foo {
                        public static function bar(): int { return 1; }
                    }

                    /**
                     * @template T
                     * @template U of T
                     * @param T $object
                     * @param U $other
                     */
                    function foo(mixed $object, mixed $other): int {
                        if ($object instanceof Foo) {
                            return $object::bar();
                        }

                        return $other instanceof Foo ? $other::bar() : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticMethodOfTheClassATemplateIsIntersectedWith' => [
                'code' => '<?php
                    final class Foo {
                        public static function bar(): int { return 1; }
                    }

                    /**
                     * @template T of object
                     * @param T&Foo $object
                     */
                    function foo(object $object): int {
                        $result = $object::bar();
                        return $result;
                    }',
            ],
            'staticMethodOfATemplateNarrowedToAMissingClass' => [
                'code' => '<?php
                    /**
                     * @template T of object
                     * @param T $object
                     */
                    function guarded(object $object): void {
                        if (class_exists("Missing") && $object instanceof Missing) {
                            $object::bar();
                        }
                    }

                    /**
                     * @template T
                     * @param T $object
                     */
                    function suppressed(mixed $object): void {
                        if ($object instanceof OtherMissing) {
                            $object::bar();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass'],
                'php_version' => '8.0',
            ],
            'staticOfTheCallerGivenToATemplateIsNotTheCalledClass' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    class Foo
                    {
                        /**
                         * @template T
                         * @param T $value
                         * @return Box<T>|static
                         */
                        public static function wrap(mixed $value): Box|static { return new Box(); }

                        /**
                         * @template T
                         * @param T $value
                         * @return Box<T>
                         */
                        public static function box(mixed $value): Box { return new Box(); }

                        /**
                         * @template T
                         * @param T $value
                         * @return Box<T>|static
                         */
                        public function iwrap(mixed $value): Box|static { return new Box(); }

                        public function test(Child $c): void
                        {
                            $a = FinalChild::wrap($this);
                            /** @psalm-check-type-exact $a = Box<Foo&static>|FinalChild */
                            $b = Child::wrap($this);
                            /** @psalm-check-type-exact $b = Box<Foo&static>|Child */
                            $f = $c->iwrap($this);
                            /** @psalm-check-type-exact $f = Box<Foo&static>|Child */
                        }
                    }

                    class Child extends Foo {}

                    final class FinalChild extends Foo {}',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
                'php_version' => '8.0',
            ],
            'thisGivenToAnUnboundTemplateOfAFinalReceiverIsNotCoerced' => [
                'code' => '<?php
                    class CBase
                    {
                        /**
                         * @template T
                         * @param T $value
                         * @return T
                         */
                        public function plain($value)
                        {
                            return $value;
                        }

                        /**
                         * @template T
                         * @param T $value
                         * @return (T is static ? "s" : "o")
                         */
                        public function cond($value): string
                        {
                            return "o";
                        }

                        public function run(CFinal $final): void
                        {
                            $r = $final->plain($this);
                            /** @psalm-check-type-exact $r = CBase&static */
                            $final->cond($this);
                        }
                    }

                    final class CFinal extends CBase {}',
                'assertions' => [],
                'ignored_issues' => ['ClassMustBeFinal'],
            ],
            'argumentAssigningNullToTheReceiverLeavesItNull' => [
                'code' => '<?php
                    final class Box {
                        public function foo(mixed $_x): self {
                            return $this;
                        }
                    }

                    /** @param-out null $x */
                    function clear(mixed &$x): int {
                        $x = null;
                        return 1;
                    }

                    function assigned(Box $h): void {
                        $h->foo($h = null);
                        /** @psalm-check-type-exact $h = null */;
                    }

                    function nullsafe(?Box $h): void {
                        $h?->foo($h = null);
                        /** @psalm-check-type-exact $h = null */;
                    }

                    function byReference(Box $h): void {
                        $h->foo(clear($h));
                        /** @psalm-check-type-exact $h = null */;
                    }

                    final class Conn {
                        public function close(mixed $_x = null): void {}
                    }

                    final class Holder {
                        public ?Conn $conn = null;

                        public function shut(): void {
                            if ($this->conn) {
                                $this->conn->close($this->conn = null);
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'argumentDestructuringNullIntoTheReceiverLeavesItNull' => [
                'code' => '<?php
                    final class Box {
                        public function foo(mixed $_x): self {
                            return $this;
                        }
                    }

                    function plain(Box $h): void {
                        $h->foo([$h] = [null]);
                        /** @psalm-check-type-exact $h = null */;
                    }

                    function listSyntax(Box $h): void {
                        $h->foo(list($h) = [null]);
                        /** @psalm-check-type-exact $h = null */;
                    }

                    function keyed(Box $h): void {
                        $h->foo(["k" => $h] = ["k" => null]);
                        /** @psalm-check-type-exact $h = null */;
                    }

                    function nested(Box $h): void {
                        $h->foo([[$h]] = [[null]]);
                        /** @psalm-check-type-exact $h = null */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'argumentClosureKeepsTheReceiverNarrowedUnlessItCapturesItByReference' => [
                'code' => '<?php
                    final class Box {
                        public function foo(mixed $_x): self {
                            return $this;
                        }
                    }

                    function arrow(?Box $h): void {
                        $h->foo(fn() => $h = null);
                        /** @psalm-check-type-exact $h = Box */;
                    }

                    function byValue(?Box $h): void {
                        $h->foo(function () use ($h): void {
                            $h = null;
                        });
                        /** @psalm-check-type-exact $h = Box */;
                    }

                    function byReference(?Box $h): void {
                        $h->foo(function () use (&$h): void {
                            $h = null;
                        });
                        /** @psalm-check-type-exact $h = Box|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullReference'],
                'php_version' => '8.0',
            ],
            'argumentAssigningTheVariableHoldingTheReceiverDoesNotNarrowTheReceiver' => [
                'code' => '<?php
                    final class Box {
                        public function foo(mixed $_x): self {
                            return $this;
                        }
                    }

                    final class A {
                        public ?Box $b = null;
                    }

                    function plain(A $a): void {
                        $a->b->foo($a = new A());
                        $b = $a->b;
                        /** @psalm-check-type-exact $b = Box|null */;
                    }

                    function nullsafe(A $a): void {
                        $a->b?->foo($a = new A());
                        $b = $a->b;
                        /** @psalm-check-type-exact $b = Box|null */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullReference'],
                'php_version' => '8.0',
            ],
            'psalmOverloadOfAConstructorOfAGenericClass' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /**
                         * @psalm-overload (T $value)
                         * @psalm-overload (T $value, int $n)
                         */
                        public function __construct(mixed $value, int $n = 0) {
                        }
                    }

                    $one = new Box(1);
                    $two = new Box("x", 2);',
                'assertions' => [
                    '$one===' => 'Box<1>',
                    '$two===' => "Box<'x'>",
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmOverloadOfAConstructorIsChosenByNamedArgumentsSelfAndParent' => [
                'code' => '<?php
                    class Connection {
                        /**
                         * @psalm-overload (string $dsnOrHost)
                         * @psalm-overload (string $dsnOrHost, int $port)
                         */
                        public function __construct(string $dsnOrHost, ?int $port = null) {
                        }

                        public static function memory(): self {
                            return new self("sqlite::memory:");
                        }
                    }

                    final class Pooled extends Connection {
                        public function __construct(string $host) {
                            parent::__construct($host, 5432);
                        }
                    }

                    $named = new Connection(dsnOrHost: "localhost", port: 3306);
                    $memory = Connection::memory();',
                'assertions' => [
                    '$named===' => 'Connection',
                    '$memory===' => 'Connection',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmOverloadOfAConstructorFallsBackToTheRealSignature' => [
                'code' => '<?php
                    class View {
                        /**
                         * @psalm-overload (int $x)
                         * @psalm-overload (string $x)
                         */
                        public function __construct(int|string $x) {}
                    }

                    final class Sub extends View {
                        public function __construct(int|string $y) {
                            parent::__construct($y);
                        }
                    }

                    function create(int|string $v): View {
                        return new View($v);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmOverloadOfAConstructorAcceptsEachDeclaredSignature' => [
                'code' => '<?php
                    class Connection {
                        /**
                         * @psalm-overload (string $dsnOrHost)
                         * @psalm-overload (string $dsnOrHost, int $port)
                         */
                        public function __construct(string $dsnOrHost, ?int $port = null) {
                        }
                    }

                    final class Pooled extends Connection {}

                    $first = new Connection("sqlite::memory:");
                    $second = new Connection("localhost", 3306);
                    $third = new Pooled("localhost", 3306);',
                'assertions' => [
                    '$first===' => 'Connection',
                    '$second===' => 'Connection',
                    '$third===' => 'Pooled',
                ],
            ],
            'soapClientSetLocationReturnsNullWhenNoLocationWasSet' => [
                'code' => '<?php
                    function f(SoapClient $client): string {
                        $old = $client->__setLocation("http://example.org");

                        if ($old === null) {
                            return "none";
                        }

                        return $old;
                    }

                    final class Soap extends SoapClient {
                        #[Override]
                        public function __setLocation(?string $location = null): ?string {
                            return null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmOverloadOfAStaticMethodIsNotChosenForAFirstClassCallable' => [
                'code' => '<?php
                    final class Picker {
                        /**
                         * @psalm-overload (int $x): int
                         * @psalm-overload (string $x): string
                         */
                        public static function pick(int|string $x): int|string {
                            return $x;
                        }
                    }

                    $f = Picker::pick(...);
                    $r = $f(1);',
                'assertions' => [
                    '$r===' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadOfAMethodIsChosenByTheArguments' => [
                'code' => '<?php
                    interface Query {}
                    final class LimitedQuery implements Query {}
                    final class UnlimitedQuery implements Query {}
                    final class PagedResult {}
                    final class PlainResult {}

                    class Repository {
                        /**
                         * @psalm-overload (LimitedQuery $query): PagedResult
                         * @psalm-overload (UnlimitedQuery $query): PlainResult
                         */
                        public function search(Query $query): object {
                            return new PlainResult();
                        }
                    }

                    final class Child extends Repository {}

                    $repository = new Child();

                    $paged = $repository->search(new LimitedQuery());
                    $plain = $repository->search(new UnlimitedQuery());',
                'assertions' => [
                    '$paged===' => 'PagedResult',
                    '$plain===' => 'PlainResult',
                ],
            ],
            'psalmOverloadOfAStaticMethodIsChosenByTheArguments' => [
                'code' => '<?php
                    final class Registry {
                        /**
                         * @psalm-overload (string $id): int
                         * @psalm-overload (int $id): string
                         */
                        public static function find(string|int $id): int|string {
                            return 0;
                        }
                    }

                    $byName = Registry::find("a");
                    $byId = Registry::find(1);',
                'assertions' => [
                    '$byName===' => 'int',
                    '$byId===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadOfAMethodOfAnInterfaceIsChosenByTheArguments' => [
                'code' => '<?php
                    interface Finder {
                        /**
                         * @psalm-overload (string $id): int
                         * @psalm-overload (int $id): string
                         */
                        public function find(string|int $id): int|string;
                    }

                    function check(Finder $finder): void {
                        $byName = $finder->find("a");
                        $byId = $finder->find(1);

                        /** @psalm-check-type-exact $byName = int */
                        /** @psalm-check-type-exact $byId = string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadOfAMethodReturnsSelfAndStaticOfTheCalledClass' => [
                'code' => '<?php
                    class Base {
                        /**
                         * @psalm-overload (string $argument): self
                         * @psalm-overload (int $argument): static
                         */
                        public function with(string|int $argument): static {
                            return $this;
                        }
                    }

                    final class Child extends Base {}

                    $child = new Child();

                    $byName = $child->with("x");
                    $byId = $child->with(1);',
                'assertions' => [
                    '$byName===' => 'Base',
                    '$byId===' => 'Child',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadOfAMethodWithAUnionArgumentFallsBackToTheRealSignature' => [
                'code' => '<?php
                    final class Picker {
                        /**
                         * @psalm-overload (int $x): int
                         * @psalm-overload (string $x): string
                         */
                        public function pick(int|string $x): int|string {
                            return $x;
                        }
                    }

                    /** @var int|string $v */
                    $either = (new Picker())->pick($v);
                    $int = (new Picker())->pick(1);',
                'assertions' => [
                    '$either===' => 'int|string',
                    '$int===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmOverloadOfAStaticMethodWithAUnionArgumentFallsBackToTheRealSignature' => [
                'code' => '<?php
                    final class Picker {
                        /**
                         * @psalm-overload (int $x): int
                         * @psalm-overload (string $x): string
                         */
                        public static function pick(int|string $x): int|string {
                            return $x;
                        }
                    }

                    /** @var int|string $v */
                    $either = Picker::pick($v);
                    $int = Picker::pick(1);',
                'assertions' => [
                    '$either===' => 'int|string',
                    '$int===' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'psalmOverloadOfAMethodKeepsTheByReferenceOfTheRealParameter' => [
                'code' => '<?php
                    final class Filler {
                        /**
                         * @param-out list<int> $a
                         * @psalm-overload (array $a): void
                         */
                        public function fill(array &$a): void {
                            $a = [1];
                        }
                    }

                    $arr = ["x"];
                    (new Filler())->fill($arr);',
                'assertions' => [
                    '$arr===' => 'list<int>',
                ],
            ],
            'methodWithOverloadsAsAFirstClassCallableKeepsItsOwnSignature' => [
                'code' => '<?php
                    final class Picker {
                        /**
                         * @psalm-overload (string $a): int
                         * @psalm-overload (int $a): string
                         */
                        public function pick(string|int $a): int|string {
                            return 0;
                        }
                    }

                    $callable = (new Picker())->pick(...);
                    $result = $callable("a");',
                'assertions' => [
                    '$result===' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAStaticMethodVisibleFromTheScope' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        private static function priv(): int { return 1; }
                        protected static function prot(): int { return 1; }

                        /** @return list<Closure> */
                        public static function own(): array {
                            return [self::priv(...), static::priv(...), A::priv(...), self::prot(...)];
                        }
                    }

                    final class B extends A {
                        /** @return list<Closure> */
                        public static function inherited(): array {
                            return [parent::prot(...), self::prot(...), static::prot(...), A::prot(...)];
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => ['UnsafeStaticAccess'],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAnInaccessibleStaticMethodGoesToCallStatic' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        /** @param array<mixed> $args */
                        public static function __callStatic(string $name, array $args): string {
                            return $name;
                        }

                        private static function priv(): int { return 1; }
                    }

                    $_f = A::priv(...);
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAnInaccessibleStaticMethodGoesToItsMethodTag' => [
                'code' => <<<'PHP'
                    <?php
                    /** @method static string priv() */
                    final class A {
                        private static function priv(): int { return 1; }
                    }

                    $f = A::priv(...);
                    $r = $f();
                    PHP,
                'assertions' => [
                    '$r===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAnInaccessibleStaticMethodKeepsItsSignature' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        private static function priv(int $i): string { return (string) $i; }
                    }

                    /** @psalm-suppress InaccessibleMethod */
                    $f = A::priv(...);
                    $r = $f(1);
                    PHP,
                'assertions' => [
                    '$r===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'methodOverridingOneWithOverloadsUsesItsOwnSignature' => [
                'code' => '<?php
                    class Base {
                        /**
                         * @psalm-overload (string $a): int
                         * @psalm-overload (int $a): string
                         */
                        public function pick(string|int $a): int|string {
                            return 0;
                        }
                    }

                    final class Child extends Base {
                        #[Override]
                        public function pick(string|int $a): int|string {
                            return 1;
                        }
                    }

                    $result = (new Child())->pick("a");',
                'assertions' => [
                    '$result===' => 'int|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'overloadWithStaticParamOnDeclaredMethod' => [
                'code' => '<?php
                    class RealOv {
                        /**
                         * @psalm-overload (static $o): int
                         * @psalm-overload (int $o): string
                         * @param static|int $o
                         * @return int|string
                         */
                        public function pick($o) {
                            return $o instanceof self ? 1 : "a";
                        }

                        public function inside(): int {
                            return $this->pick($this);
                        }
                    }

                    final class FinalOv extends RealOv {}

                    function realov(RealOv $r, FinalOv $f): array {
                        $a = $r->pick($r);
                        $b = $f->pick($f);
                        $c = $r->pick(1);
                        return [$a, $b, $c];
                    }',
                'assertions' => [],
                'ignored_issues' => ['ArgumentTypeCoercion'],
            ],
            'overloadWithStaticParamOnDeclaredStaticMethod' => [
                'code' => '<?php
                    class RealStaticOv {
                        /**
                         * @psalm-overload (static $o): int
                         * @psalm-overload (int $o): string
                         * @param static|int $o
                         * @return int|string
                         */
                        public static function pick($o) {
                            return $o instanceof self ? 1 : "a";
                        }

                        public function inside(): int {
                            return static::pick($this);
                        }
                    }

                    $a = RealStaticOv::pick(new RealStaticOv());
                    $b = RealStaticOv::pick(1);',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'string',
                ],
            ],
            'argumentsOfACallANullsafeOperatorShortCircuits' => [
                'code' => '<?php
                    final class Entry {
                        public DateTime $date;
                        public string $format = "Y";

                        public function __construct() {
                            $this->date = new DateTime();
                        }

                        public function self(): self {
                            return $this;
                        }
                    }

                    function age(?Entry $entry): ?DateInterval {
                        return $entry?->date->diff($entry->date);
                    }

                    function formatted(?Entry $entry): ?string {
                        return $entry?->self()->date->diff($entry->date)->format($entry->format);
                    }

                    function checked(?Entry $entry): void {
                        if ($entry?->self()->date->format($entry->format) !== null) {
                            /** @psalm-check-type-exact $entry = Entry */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'memoizedResultOfACallGivenArgumentsIsNarrowed' => [
                'code' => '<?php
                    final class Translations {
                        /** @param array<string, string> $translations */
                        public function __construct(private array $translations) {}

                        /** @psalm-capabilities read-props */
                        public function get(string $locale): ?string {
                            return $this->translations[$locale] ?? null;
                        }
                    }

                    function getLocale(): string {
                        return "en";
                    }

                    $t = new Translations(["en" => "Hello"]);
                    $locale = getLocale();
                    $en = $t->get("en") !== null ? $t->get("en") : "none";
                    $de = $t->get("en") !== null ? $t->get("de") : "none";
                    $any = $t->get($locale) !== null ? $t->get($locale) : "none";
                    $get = $t->get(...);',
                'assertions' => [
                    '$en===' => 'string',
                    '$de===' => 'null|string',
                    '$any===' => 'string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'memoizedResultOfACallGivenANarrowedArgumentIsNarrowedToo' => [
                'code' => '<?php
                    final class Lookup {
                        /**
                         * @psalm-mutation-free
                         * @return ($key is int ? int : string)
                         */
                        public function get(int|string $key): int|string {
                            return $key;
                        }
                    }

                    function f(Lookup $lookup, int|string $key): int {
                        $lookup->get($key);
                        return is_int($key) ? $lookup->get($key) : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'offsetsAndNamesANullsafeOperatorShortCircuits' => [
                'code' => '<?php
                    final class Row {
                        public string $key = "k";
                        /** @var "row" */
                        public string $name = "row";
                        /** @var array<string, Row> */
                        public array $rows = [];
                        public Row $row;
                        public ?Row $next = null;

                        public function __construct() {
                            $this->row = $this;
                        }

                        public static function size(string $s): int {
                            return strlen($s);
                        }
                    }

                    function offset(?Row $row): ?Row {
                        return $row?->rows[$row->key];
                    }

                    function offsetOfALaterLink(?Row $row): ?string {
                        return $row?->row->rows[strtolower($row->key)]->row->key;
                    }

                    function offsetAfterTwoOperators(?Row $row): ?string {
                        return $row?->next?->rows[$row->next->key]->key;
                    }

                    function coalesced(?Row $row): string {
                        return $row?->rows[$row->key]->key ?? "";
                    }

                    function propertyName(?Row $row): ?Row {
                        return $row?->row->{$row->name};
                    }

                    function staticArgument(?Row $row): ?int {
                        return $row?->row::size($row->key);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'conditionOnAChainWithAnOffsetANullsafeOperatorShortCircuits' => [
                'code' => '<?php
                    final class Row {
                        public string $key = "k";
                        /** @var array<string, ?Row> */
                        public array $gaps = [];
                    }

                    function compared(?Row $row): string {
                        return $row?->gaps[$row->key] !== null ? $row->key : "";
                    }

                    function isPresent(?Row $row): string {
                        return isset($row?->gaps[$row->key]) ? $row->key : "";
                    }

                    function isNotEmpty(?Row $row): string {
                        return !empty($row?->gaps[$row->key]) ? $row->key : "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'issetOfAChainWithArgumentsNarrowsTheReceiverOfItsNullsafeOperator' => [
                'code' => '<?php
                    final class Row {
                        public string $key = "k";
                        /** @var array<string, Row> */
                        public array $rows = [];
                        public Row $row;
                        public ?Row $next = null;

                        public function __construct() {
                            $this->row = $this;
                        }

                        public function find(string $key): ?Row {
                            return $this->rows[$key] ?? null;
                        }
                    }

                    function keyOf(?Row $row): string {
                        return isset($row?->row->find("a")->next) ? $row->key : "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'missingItemBeforeAChainWithAnOffsetANullsafeOperatorShortCircuits' => [
                'code' => '<?php
                    final class Row {
                        /** @var array<string, Row> */
                        public array $rows = [];
                    }

                    /** @param array<string, Row> $a */
                    function coalesced(array $a, string $k): ?Row {
                        return $a[$k]?->rows[strtolower($k)] ?? null;
                    }

                    /** @param array<string, Row> $a */
                    function isPresent(array $a, string $k): bool {
                        return isset($a["x"]?->rows[strtolower($k)]);
                    }

                    /** @param array{x?: Row} $a */
                    function isEmpty(array $a, string $k): bool {
                        return empty($a["x"]?->rows[strtolower($k)]);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assignmentBeforeAChainWithAnOffsetANullsafeOperatorShortCircuits' => [
                'code' => '<?php
                    final class Row {
                        /** @var array<string, Row> */
                        public array $rows = [];
                    }

                    function find(): ?Row {
                        return rand(0, 1) ? new Row() : null;
                    }

                    function f(string $k): ?Row {
                        return ($row = find())?->rows[strtolower($k)];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'assertionOfAStaticCallANullsafeOperatorShortCircuits' => [
                'code' => '<?php
                    final class Row {
                        public function self(): self {
                            return $this;
                        }

                        /** @psalm-assert-if-true string $value */
                        public static function isString(mixed $value): bool {
                            return is_string($value);
                        }
                    }

                    function length(?Row $row, mixed $value): int {
                        return $row?->self()::isString($value) ? strlen($value) : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'memoizedResultForgottenWhenAPropertyOfTheObjectIsWritten' => [
                'code' => '<?php
                    final class Tokens {
                        /** @var list<string> */
                        private array $tokens = ["update", "set"];
                        private int $position = 0;
                        private ?string $name = null;

                        /** @psalm-capabilities read-props */
                        private function peek(): ?string {
                            return $this->tokens[$this->position] ?? null;
                        }

                        /** @psalm-capabilities read-props */
                        private function hasName(): bool {
                            return $this->name !== null;
                        }

                        public function increment(): void {
                            if ($this->peek() === "update") {
                                $this->position++;
                                if ($this->peek() === "set") {}
                            }
                        }

                        public function assign(): void {
                            if ($this->peek() === "update") {
                                $this->position = $this->position + 1;
                                if ($this->peek() === "set") {}
                            }
                        }

                        public function assignElement(): void {
                            if ($this->peek() === "update") {
                                $this->tokens[0] = "set";
                                if ($this->peek() === "set") {}
                            }
                        }

                        public function sortProperty(): void {
                            if ($this->peek() === "update") {
                                sort($this->tokens);
                                if ($this->peek() === "set") {}
                            }
                        }

                        public function unsetProperty(): void {
                            if ($this->hasName()) {
                                unset($this->name);
                                if ($this->hasName()) {}
                            }
                        }
                    }',
            ],
            'nullsafeChainWithPlainLinkNotIdenticalToNullNarrowsReceiver' => [
                'code' => '<?php
                    final class P {
                        public int $v = 0;
                    }

                    final class Q {
                        public P $p;

                        public function __construct() {
                            $this->p = new P();
                        }
                    }

                    function a(?Q $q): void {
                        if ($q?->p->v !== null) {
                            echo $q->p->v;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainWithTwoHopsComparedToNullNarrowsEveryReceiver' => [
                'code' => '<?php
                    final class Box {
                        public function get(): self { return $this; }
                    }

                    final class Holder {
                        public ?Box $box = null;
                    }

                    function notNull(?Holder $h): void {
                        if ($h?->box?->get() !== null) {
                            /** @psalm-check-type-exact $h = Holder */;
                            $h->box->get();
                        }
                    }

                    function nullLeaves(?Holder $h): void {
                        if (null === $h?->box?->get()) {
                            return;
                        }

                        /** @psalm-check-type-exact $h = Holder */;
                        $h->box->get();
                    }

                    function withAPlainLinkAfter(?Holder $h): void {
                        if ($h?->box?->get()->get() !== null) {
                            /** @psalm-check-type-exact $h = Holder */;
                            $h->box->get();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCallTakingTheOffsetOfItsReceiverNarrowsIt' => [
                'code' => '<?php
                    final class Box {
                        public function get(): self { return $this; }
                        public function ok(string $_key): bool { return (bool) rand(0, 1); }
                    }

                    /** @param array<string, Box|null> $boxes */
                    function f(array $boxes, string $key): void {
                        if ($boxes[$key]?->ok($key)) {
                            $boxes[$key]->ok("a");
                        }

                        if ($boxes[$key]?->get()->ok($key)) {
                            $boxes[$key]->ok("a");
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedStringArrayOffset'],
                'php_version' => '8.0',
            ],
            'truthyNullsafeChainNarrowsEveryReceiver' => [
                'code' => '<?php
                    final class Box {
                        public ?Box $next = null;
                        /** @var array<string, bool> */
                        public array $flags = [];
                        public function get(): self { return $this; }
                        public function ok(): bool { return (bool) rand(0, 1); }
                    }

                    function severalNullsafeLinks(?Box $box): void {
                        if ($box?->next?->next?->ok()) {
                            /** @psalm-check-type-exact $box = Box */;
                            $box->next->next->ok();
                        } else {
                            /** @psalm-check-type-exact $box = Box|null */;
                        }
                    }

                    function plainLinksAfter(?Box $box): void {
                        if (!$box?->get()->get()->ok()) {
                            /** @psalm-check-type-exact $box = Box|null */;
                            return;
                        }

                        /** @psalm-check-type-exact $box = Box */;
                    }

                    function offsetAfter(?Box $box): void {
                        if ($box?->get()->flags["a"]) {
                            /** @psalm-check-type-exact $box = Box */;
                        }
                    }

                    function assigned(?Box $box): void {
                        if ($found = $box?->next?->get()) {
                            $found->ok();
                        } else {
                            /** @psalm-check-type-exact $found = null */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainWithTwoHopsAndArgumentsWithoutAnIdNarrowsEveryReceiver' => [
                'code' => '<?php
                    final class Box {
                        public function find(string $_k): self { return $this; }
                    }

                    final class Holder {
                        public ?Box $box = null;
                    }

                    function literal(?Holder $h): void {
                        if ($h?->box?->find("x") !== null) {
                            /** @psalm-check-type-exact $h = Holder */;
                            $h->box->find("y");
                        }
                    }

                    function call(?Holder $h, string $k): void {
                        if ($h?->box?->find(strtolower($k)) !== null) {
                            /** @psalm-check-type-exact $h = Holder */;
                            $h->box->find($k);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainWithTwoHopsEndingInAFirstClassCallableIsAnalysed' => [
                'code' => '<?php
                    final class Box {
                        public function get(): self { return $this; }
                    }

                    final class Holder {
                        public ?Box $box = null;
                    }

                    function f(?Holder $h): void {
                        if ($h?->box?->get(...) !== null) {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nullsafePropertyComparedToNullNarrowsTheReceiverAndTheProperty' => [
                'code' => '<?php
                    final class B {
                        public ?string $value = null;
                        public ?B $child = null;
                    }
                    final class A {
                        public ?B $b = null;
                    }
                    function takesString(string $value): string {
                        return $value;
                    }
                    function takesB(B $b): string {
                        return "";
                    }
                    function strict(A $a): string {
                        if ($a->b?->value !== null) {
                            return takesString($a->b?->value);
                        }
                        return "";
                    }
                    function plain(A $a): string {
                        if ($a->b?->value !== null) {
                            return takesString($a->b->value);
                        }
                        return "";
                    }
                    function loose(A $a): string {
                        if ($a->b?->value != null) {
                            return takesString($a->b?->value);
                        }
                        return "";
                    }
                    function reversed(A $a): string {
                        if (null !== $a->b?->value) {
                            return takesString($a->b?->value);
                        }
                        return "";
                    }
                    function truthy(A $a): string {
                        if ($a->b?->child) {
                            return takesB($a->b?->child);
                        }
                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
                'php_version' => '8.0',
            ],
            'nullsafePropertyNarrowedByConditionHasTheNonNullType' => [
                'code' => '<?php
                    final class B {
                        public ?string $value = null;
                    }
                    final class A {
                        public ?B $b = null;
                    }
                    function f(A $a): int|string {
                        return $a->b?->value !== null ? $a->b?->value : 1;
                    }
                    $narrowed = f(new A());',
                'assertions' => [
                    '$narrowed' => 'int|string',
                ],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
                'php_version' => '8.0',
            ],
            'instantiateFromObjectOfSafeClasses' => [
                'code' => '<?php
                    final class F {}

                    /**
                     * @psalm-consistent-constructor
                     */
                    class C {
                        public function __construct(int $i) {}
                    }

                    function fromFinal(F $f): F {
                        return new $f();
                    }

                    function fromConsistent(C $c): C {
                        return new $c(1);
                    }',
            ],
            'instantiateFromObjectWhoseConstructorCannotChange' => [
                'code' => '<?php
                    class FinalConstructor {
                        final public function __construct(public int $i = 0) {}
                    }

                    /** @final */
                    class DocblockFinal {
                        public function __construct(public int $i = 0) {}
                    }

                    interface Buildable {
                        public function __construct(int $i);
                    }

                    class Impl implements Buildable {
                        public function __construct(public int $i) {}
                    }

                    function fromFinalConstructor(FinalConstructor $o): FinalConstructor {
                        return new $o();
                    }

                    function fromDocblockFinal(DocblockFinal $o): DocblockFinal {
                        return new $o();
                    }

                    function fromInterfaceConstructor(Impl $o): Impl {
                        return new $o(1);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'instantiateFromObjectOfAnAnonymousClass' => [
                'code' => '<?php
                    function f(): object {
                        $a = new class {
                            public function __construct(public int $i = 0) {}
                        };

                        return new $a();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'propertyUnsetInABranchIsNotRestoredAfterIt' => [
                'code' => '<?php
                    final class Box {
                        public ?int $v = null;
                    }

                    function unsetProp(Box $b): ?string {
                        if ($b->v !== null) {
                            unset($b->v);
                        }

                        return $b->v;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyFetchNotIdenticalToNullNarrowsReceiver' => [
                'code' => '<?php
                    final class P {
                        public int $v = 0;
                        public ?P $next = null;
                    }

                    function a(?P $p): int {
                        if ($p?->v !== null) {
                            return $p->v;
                        }

                        return 0;
                    }
',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyFetchIdenticalToNullOfAPropertyThatIsNeverNull' => [
                'code' => '<?php
                    final class P {
                        public int $v = 0;
                    }

                    function a(?P $p): int {
                        if ($p?->v === null) {
                            return 0;
                        }

                        return $p->v;
                    }

                    function b(?P $p): int {
                        return $p?->v !== null ? $p->v : 0;
                    }
',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedMemoizedGetterIsNotNarrowedAfterABranchThatMutatesItsReceiver' => [
                'code' => '<?php
                    final class Quote {}

                    final class Order {
                        private int $counter = 0;

                        /**
                         * @return false|Quote
                         * @psalm-mutation-free
                         */
                        public function quote() {
                            return $this->counter > 0 ? new Quote() : false;
                        }

                        public function touch(): void {
                            $this->counter++;
                        }
                    }

                    $o = new Order();

                    if (!$o->quote()) {
                        $o->touch();
                    }

                    $q = $o->quote();',
                'assertions' => ['$q===' => 'Quote|false'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'memoizedGetterIsNotNarrowedAfterABranchThatMutatesItsReceiver' => [
                'code' => '<?php
                    final class Quote {
                        public function amount(): int {
                            return 1;
                        }
                    }

                    final class Order {
                        private int $counter = 0;

                        /**
                         * @return false|Quote
                         * @psalm-mutation-free
                         */
                        public function quote() {
                            return $this->counter > 0 ? new Quote() : false;
                        }

                        public function touch(): void {
                            $this->counter++;
                        }
                    }

                    function f(Order $o): int {
                        $total = 0;

                        if ($o->quote() instanceof Quote) {
                            $total += $o->quote()->amount();
                            $o->touch();
                        }

                        if ($o->quote() && $o->quote()->amount() > 0) {
                            $total++;
                        }

                        return $total;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeMethodCallNotIdenticalToNullNarrowsReceiver' => [
                'code' => '<?php
                    final class B {
                        public function test(): bool {
                            return true;
                        }

                        public function exec(): void {}
                    }

                    function a(?B $b): void {
                        if ($b?->test() !== null) {
                            $b->exec();
                        }
                    }

                    function b(?B $b): void {
                        if (null !== $b?->test()) {
                            $b->exec();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCheckInAnArmOfMatchTrueNarrowsReceiver' => [
                'code' => '<?php
                    class A {
                        public int $i = 1;
                        public ?string $s = null;
                        public ?A $n = null;

                        public function i(): int {
                            return 1;
                        }

                        public function s(): ?string {
                            return $this->s;
                        }
                    }

                    final class B extends A {}

                    function identical(?A $a): int {
                        return match (true) {
                            $a?->i() === 3 => $a->i,
                            default => 0,
                        };
                    }

                    function notNull(?A $a): int {
                        return match (true) {
                            $a?->s() !== null => $a->i,
                            default => 0,
                        };
                    }

                    function isInstanceof(?A $a): int {
                        return match (true) {
                            $a?->n instanceof B => $a->i,
                            default => 0,
                        };
                    }

                    function isString(?A $a): int {
                        return match (true) {
                            is_string($a?->s()) => $a->i,
                            default => 0,
                        };
                    }

                    function twoHops(?A $a): int {
                        return match (true) {
                            $a?->n?->i() === 3 => $a->i + $a->n->i,
                            default => 0,
                        };
                    }

                    function severalConditions(?A $a): int {
                        return match (true) {
                            $a?->i() === 3, $a?->i() === 4 => $a->i,
                            default => 0,
                        };
                    }

                    function matchFalse(?A $a): int {
                        return match (false) {
                            $a?->i() !== 3 => $a->i,
                            default => 0,
                        };
                    }

                    function isNull(?A $a): int {
                        return match (true) {
                            $a?->s === null => 0,
                            default => strlen($a->s),
                        };
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCheckComparedToABoolLiteralNarrowsReceiver' => [
                'code' => '<?php
                    class A {
                        public int $i = 1;
                        public ?string $s = null;
                        public ?A $n = null;

                        public function i(): int {
                            return 1;
                        }

                        public function s(): ?string {
                            return $this->s;
                        }

                        public function b(): bool {
                            return true;
                        }

                        public function n(): ?A {
                            return $this->n;
                        }
                    }

                    final class B extends A {}

                    function identical(?A $a): int {
                        if (($a?->i() === 3) === true) {
                            return $a->i;
                        }

                        return 0;
                    }

                    function reversed(?A $a): int {
                        if (false !== (3 === $a?->i())) {
                            return $a->i;
                        }

                        return 0;
                    }

                    function notIdentical(?A $a): int {
                        if (($a?->i() !== 3) === false) {
                            return $a->i;
                        }

                        return 0;
                    }

                    function notEqual(?A $a): int {
                        if (($a?->s() != null) === true) {
                            return $a->i;
                        }

                        return 0;
                    }

                    function equal(?A $a): int {
                        if (($a?->s() == null) === false) {
                            return $a->i;
                        }

                        return 0;
                    }

                    function isInstanceof(?A $a): int {
                        if (($a?->n instanceof B) === true) {
                            return $a->i;
                        }

                        return 0;
                    }

                    function isString(?A $a): int {
                        if (is_string($a?->s()) === true) {
                            return $a->i;
                        }

                        return 0;
                    }

                    function coalesce(?A $a): int {
                        if (($a?->b() ?? false) === true) {
                            return $a->i;
                        }

                        return 0;
                    }

                    function notEmpty(?A $a): int {
                        if (empty($a?->n()) === false) {
                            return $a->i;
                        }

                        return 0;
                    }

                    function boolCast(?A $a): int {
                        if ((bool) $a?->b() === true) {
                            return $a->i;
                        }

                        return 0;
                    }

                    function earlyReturn(?A $a): int {
                        if (($a?->i() === 3) !== true) {
                            return 0;
                        }

                        return $a->i;
                    }

                    function twice(?A $a): int {
                        if ((($a?->i() === 3) === true) === true) {
                            return $a->i;
                        }

                        return 0;
                    }

                    function twoHops(?A $a): int {
                        if (($a?->n?->i() === 3) === true) {
                            return $a->i + $a->n->i;
                        }

                        return 0;
                    }

                    function property(?A $a): int {
                        if (($a?->s === null) === false) {
                            return strlen($a->s);
                        }

                        return 0;
                    }

                    function ternary(?A $a): int {
                        return ($a?->i() === 3) === true ? $a->i : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeMethodCallIdenticalToNullNarrowsReceiverAfterAnEarlyReturn' => [
                'code' => '<?php
                    final class B {
                        public function test(): int {
                            return 1;
                        }

                        public function exec(): void {}
                    }

                    function a(?B $b): void {
                        if ($b?->test() === null) {
                            return;
                        }

                        $b->exec();
                    }

                    function b(?B $b): void {
                        if (null === $b?->test()) {
                            return;
                        }

                        $b->exec();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeMethodCallLooselyEqualToNullNarrowsReceiverAfterAnEarlyReturn' => [
                'code' => '<?php
                    final class B {
                        public function test(): int {
                            return 0;
                        }

                        public function exec(): void {}
                    }

                    function a(?B $b): void {
                        if ($b?->test() == null) {
                            return;
                        }

                        $b->exec();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeMixedMethodCallIdenticalToNullNarrowsReceiverAfterAnEarlyReturn' => [
                'code' => '<?php
                    final class B {
                        public function m(): mixed {
                            return null;
                        }

                        public function exec(): void {}
                    }

                    function a(?B $b): void {
                        if ($b?->m() === null) {
                            return;
                        }

                        $b->exec();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainAfterAMixedLinkDoesNotReportTheShortCircuit' => [
                'code' => '<?php
                    final class B {
                        public function m(): mixed {
                            return null;
                        }
                    }

                    function a(?B $b): void {
                        $b?->m()->exists();
                    }

                    function c(?B $b): string {
                        return (string) $b?->m()["uuid"];
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall', 'MixedArrayAccess'],
                'php_version' => '8.0',
            ],
            'ignoredNullOfALinkInANullsafeChainStaysIgnored' => [
                'code' => '<?php
                    final class User {
                        public string $name = "a";

                        /** @psalm-ignore-nullable-return */
                        public function next(): ?User {
                            return rand(0, 1) ? new User() : null;
                        }

                        public function real(): ?User {
                            return rand(0, 1) ? new User() : null;
                        }

                        /**
                         * @return ?array<string, string>
                         * @psalm-ignore-nullable-return
                         */
                        public function items() {
                            return rand(0, 1) ? ["a" => "b"] : null;
                        }

                        public function name(): string {
                            return "a";
                        }
                    }

                    function property(?User $user): ?string {
                        return $user?->next()->name;
                    }

                    function call(?User $user): ?string {
                        return $user?->next()->next()->name();
                    }

                    function item(?User $user): ?string {
                        return $user?->items()["a"];
                    }

                    function builtin(?DOMDocument $document): ?string {
                        return $document?->documentElement->nodeName;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'memoizedGetterForgottenInAnElseifOrAnElseIsNotNarrowedAfterIt' => [
                'code' => '<?php
                    final class A {
                        private ?string $s = null;

                        /** @psalm-mutation-free */
                        public function get(): ?string {
                            return $this->s;
                        }

                        public function set(?string $s): void {
                            $this->s = $s;
                        }
                    }

                    function inElseif(A $a, int $i): void {
                        if ($a->get() !== null) {
                            if ($i === 1) {
                                echo 1;
                            } elseif ($i === 2) {
                                $a->set(null);
                            }

                            $r = $a->get();
                            /** @psalm-check-type-exact $r = null|string */
                        }
                    }

                    function inElse(A $a, bool $b): void {
                        if ($a->get() !== null) {
                            if ($b) {
                                echo 1;
                            } else {
                                $a->set(null);
                            }

                            $r = $a->get();
                            /** @psalm-check-type-exact $r = null|string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'memoizedGetterIsStillNarrowedAfterABranchThatDoesNotMutateItsReceiver' => [
                'code' => '<?php
                    final class A {
                        private ?string $s = null;

                        /** @psalm-mutation-free */
                        public function get(): ?string {
                            return $this->s;
                        }
                    }

                    function f(A $a, bool $b): string {
                        if ($a->get() !== null) {
                            if ($b) {
                                echo 1;
                            }

                            return $a->get();
                        }

                        return "";
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyIsNotNarrowedAfterABranchThatCallsAMethodChangingIt' => [
                'code' => '<?php
                    final class Quote {
                        public function amount(): int {
                            return 1;
                        }
                    }

                    final class Holder {
                        public ?Quote $quote = null;

                        public function reset(): void {
                            $this->quote = null;
                        }
                    }

                    function g(Holder $h): int {
                        if ($h->quote instanceof Quote) {
                            $h->reset();
                        }

                        return $h->quote !== null ? $h->quote->amount() : 0;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyItemIsForgottenAfterAMethodWritingItOnThis' => [
                'code' => '<?php
                    final class Foo {
                        /** @var array<string, int> */
                        public array $map = [];

                        public function g(): void {
                            $this->map["a"] = 1;
                            $this->reset();

                            if ($this->map["a"] === 1) {}
                        }

                        public function reset(): void {
                            $this->map["a"] = 2;
                        }
                    }',
            ],
            'propertyItemsAreForgottenAfterAMethodWritingThem' => [
                'code' => '<?php
                    final class Foo {
                        /** @var array<string, int> */
                        public array $map = [];
                        /** @var array<string, array<string, int>> */
                        public array $nested = [];
                        /** @var list<int> */
                        public array $list = [];

                        public function assignProperty(): void { $this->map = ["a" => 2]; }
                        public function assignItem(): void { $this->map["a"] = 2; }
                        public function assignNestedItem(): void { $this->nested["a"]["b"] = 2; }
                        public function addToItem(): void { $this->map["a"] += 1; }
                        public function incrementItem(): void { $this->map["a"]++; }
                        public function destructureIntoItem(): void { [$this->map["a"]] = [2]; }
                        public function destructureIntoProperty(): void { [$this->map] = [["a" => 2]]; }
                        public function iterateIntoItem(): void { foreach ([2] as $this->map["a"]) {} }
                        public function unsetItem(): void { unset($this->map["a"]); }
                        public function append(): void { $this->list[] = 2; }
                    }

                    $foo = new Foo();

                    $foo->map["a"] = 1;
                    $foo->assignProperty();
                    $a = $foo->map["a"];

                    $foo->map["a"] = 1;
                    $foo->assignItem();
                    $b = $foo->map["a"];

                    $foo->nested["a"]["b"] = 1;
                    $foo->assignNestedItem();
                    $c = $foo->nested["a"]["b"];

                    $foo->map["a"] = 1;
                    $foo->addToItem();
                    $d = $foo->map["a"];

                    $foo->map["a"] = 1;
                    $foo->incrementItem();
                    $e = $foo->map["a"];

                    $foo->map["a"] = 1;
                    $foo->destructureIntoItem();
                    $f = $foo->map["a"];

                    $foo->map["a"] = 1;
                    $foo->destructureIntoProperty();
                    $g = $foo->map["a"];

                    $foo->map["a"] = 1;
                    $foo->iterateIntoItem();
                    $h = $foo->map["a"];

                    $foo->map["a"] = 1;
                    $foo->unsetItem();
                    $i = $foo->map;

                    $foo->list = [1];
                    $foo->append();
                    $j = $foo->list;',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'int',
                    '$c===' => 'int',
                    '$d===' => 'int',
                    '$e===' => 'int',
                    '$f===' => 'int',
                    '$g===' => 'int',
                    '$h===' => 'int',
                    '$i===' => 'array<string, int>',
                    '$j===' => 'list<int>',
                ],
            ],
            'nullablePropertyStaysNonNullAfterAMethodWritingAnItemOfIt' => [
                'code' => '<?php
                    final class Foo {
                        /** @var array<string, int>|null */
                        public ?array $map = null;

                        public function add(): void { $this->map["a"] = 2; }

                        public function remove(): void {
                            if ($this->map !== null) {
                                unset($this->map["a"]);
                            }
                        }
                    }

                    $foo = new Foo();
                    $foo->map = ["a" => 1];
                    $foo->add();
                    $a = $foo->map;

                    $foo->map = null;
                    $foo->remove();
                    $b = $foo->map;',
                'assertions' => [
                    '$a===' => 'array<string, int>',
                    '$b===' => 'array<string, int>|null',
                ],
            ],
            'falsablePropertyStaysNonFalseAfterAMethodWritingAnItemOfIt' => [
                'code' => '<?php
                    final class Foo {
                        /** @var array<string, int>|false */
                        public $map = false;

                        /** @var array<string, int>|bool */
                        public $boolMap = false;

                        public function add(): void {
                            if ($this->map !== false) {
                                $this->map["a"] = 2;
                            }
                        }

                        public function addToBoolMap(): void {
                            if (is_array($this->boolMap)) {
                                $this->boolMap["a"] = 2;
                            }
                        }

                        /** @var array<string, int>|true */
                        public $trueMap = true;

                        public function addToTrueMap(): void {
                            if (is_array($this->trueMap)) {
                                $this->trueMap["a"] = 2;
                            }
                        }

                        /** @var array<string, int>|int */
                        public $intMap = 0;

                        /** @var iterable<string, int>|null */
                        public $iterableMap = null;

                        public function addToIterableMap(): void {
                            if ($this->iterableMap === null) {
                                $this->iterableMap["a"] = 2;
                            }
                        }

                        public function addToIntMap(): void {
                            if (is_array($this->intMap)) {
                                $this->intMap["a"] = 2;
                            }
                        }
                    }

                    $foo = new Foo();
                    $foo->map = ["a" => 1];
                    $foo->add();
                    $a = $foo->map;

                    $foo->boolMap = ["a" => 1];
                    $foo->addToBoolMap();
                    $b = $foo->boolMap;

                    $foo->boolMap = true;
                    $foo->addToBoolMap();
                    $c = $foo->boolMap;

                    $foo->trueMap = ["a" => 1];
                    $foo->addToTrueMap();
                    $d = $foo->trueMap;

                    $foo->intMap = ["a" => 1];
                    $foo->addToIntMap();
                    $e = $foo->intMap;

                    $foo->iterableMap = null;
                    $foo->addToIterableMap();
                    $f = $foo->iterableMap;',
                'assertions' => [
                    '$a===' => 'array<string, int>',
                    '$b===' => 'array<string, int>',
                    '$c===' => 'array<string, int>|bool',
                    '$d===' => 'array<string, int>',
                    '$e===' => 'array<string, int>',
                    '$f===' => 'iterable<string, int>|null',
                ],
            ],
            'propertyOfAReceiverOfSeveralTypesMayHoldWhatTheCallLeavesItForAnyOfThem' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var array{value: T} */
                        public array $items;

                        /** @param T $v */
                        public function __construct($v) { $this->items = ["value" => $v]; }

                        public function touch(): void { $this->items["value"] = $this->items["value"]; }
                    }

                    final class A {
                        /** @var array{v: int} */
                        public array $map = ["v" => 0];

                        public function reset(): void { $this->map = ["v" => 0]; }
                    }

                    final class B {
                        /** @var array{v: string} */
                        public array $map = ["v" => ""];

                        public function reset(): void { $this->map = ["v" => ""]; }
                    }

                    /** @param Box<int>|Box<string> $box */
                    function generic(Box $box): void {
                        $box->touch();
                        $a = $box->items;
                        /** @psalm-check-type-exact $a = array{value: int|string} */
                    }

                    function plain(A|B $x): void {
                        $x->reset();
                        $b = $x->map;
                        /** @psalm-check-type-exact $b = array{v: int|string} */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyKeepsWhatItHeldForAReceiverTypeWhoseMethodDoesNotWriteIt' => [
                'code' => '<?php
                    final class A {
                        public int|string $p = 0;
                        public int $other = 0;

                        public function reset(): void { $this->other = 0; }
                    }

                    final class B {
                        public int $p = 0;

                        public function reset(): void { $this->p = 0; }
                    }

                    function ab(A|B $x): void {
                        if (is_string($x->p)) {
                            $x->reset();
                            $a = $x->p;
                            /** @psalm-check-type-exact $a = int|string */
                        }
                    }

                    function ba(B|A $x): void {
                        if (is_string($x->p)) {
                            $x->reset();
                            $b = $x->p;
                            /** @psalm-check-type-exact $b = int|string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'otherPropertiesOfAHeldObjectAreKeptAfterAMethodWritingOneOfThem' => [
                'code' => '<?php
                    final class Leaf {
                        public int $n = 0;
                        public int $m = 0;
                    }

                    final class Ctx {
                        public ?string $joinSql = null;
                        /** @var array<string, string> */
                        public array $aliases = [];
                        public int $counter = 0;
                        public Leaf $leaf;

                        public function __construct() { $this->leaf = new Leaf(); }
                    }

                    final class Persister {
                        public function __construct(public Ctx $ctx) {}

                        public function alias(string $c): string {
                            $a = "t" . $this->ctx->counter++;
                            $this->ctx->aliases[$c] = $a;
                            $this->ctx->leaf->n = 1;
                            return $a;
                        }

                        public function build(string $c): string {
                            $this->ctx->joinSql = "";
                            $this->ctx->aliases["x"] = "a";
                            $this->ctx->leaf->n = 2;
                            $this->ctx->leaf->m = 2;
                            $this->alias($c);
                            $this->ctx->joinSql .= " JOIN";

                            $aliases = $this->ctx->aliases;
                            /** @psalm-check-type-exact $aliases = array<string, string> */
                            $n = $this->ctx->leaf->n;
                            /** @psalm-check-type-exact $n = int */
                            $m = $this->ctx->leaf->m;
                            /** @psalm-check-type-exact $m = 2 */

                            return $this->ctx->joinSql;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAHeldObjectIsForgottenAfterAMethodWritingItInABranchOrUnsettingIt' => [
                'code' => '<?php
                    final class Ctx {
                        public ?string $x = null;
                        public ?string $y = null;
                        /** @var array<string, int> */
                        public array $items = [];
                    }

                    final class Holder {
                        public function __construct(public Ctx $ctx) {}

                        public function setX(): void { $this->ctx->x = null; }
                        public function addItem(): void { $this->ctx->items["k"] = 1; }
                        public function unsetX(): void { unset($this->ctx->x); }
                    }

                    function branch(Holder $h, bool $b): void {
                        $h->ctx->x = "a";
                        $h->ctx->items["k"] = 5;

                        if ($b) {
                            $h->setX();
                            $h->addItem();
                        }

                        $x = $h->ctx->x;
                        /** @psalm-check-type-exact $x = null|string */
                        $k = $h->ctx->items["k"];
                        /** @psalm-check-type-exact $k = int */
                    }

                    function unsetting(Holder $h): void {
                        $h->ctx->x = "a";
                        $h->ctx->y = "a";
                        $h->unsetX();
                        $x = $h->ctx->x;
                        /** @psalm-check-type-exact $x = null|string */
                        $y = $h->ctx->y;
                        /** @psalm-check-type-exact $y = "a" */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'propertyOfAHeldObjectIsForgottenWhenAnotherReceiverTypeReplacesTheObject' => [
                'code' => '<?php
                    final class OA { public int $q = 0; }
                    final class OB { public string $q = ""; }

                    final class A {
                        public function __construct(public OA $p) {}

                        public function m(): void { $this->p = new OA(); }
                    }

                    final class B {
                        public function __construct(public OB $p) {}

                        public function m(): void { $this->p->q = "z"; }
                    }

                    function ab(A|B $x): void {
                        $x->m();
                        $q = $x->p->q;
                        /** @psalm-check-type-exact $q = int|string */
                    }

                    function ba(B|A $x): void {
                        $x->m();
                        $q = $x->p->q;
                        /** @psalm-check-type-exact $q = int|string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'otherPropertiesOfAHeldObjectOfANonFinalClassAreKeptAfterAMethodWritingOneOfThemInPhp84' => [
                'code' => '<?php
                    class Ctx {
                        public ?string $joinSql = null;
                        /** @var array<string, string> */
                        public array $aliases = [];
                    }

                    final class Persister {
                        public function __construct(public Ctx $ctx) {}

                        public function alias(string $c): void { $this->ctx->aliases[$c] = "t"; }

                        public function build(string $c): string {
                            $this->ctx->joinSql = "";
                            $this->alias($c);
                            $this->ctx->joinSql .= " JOIN";
                            return $this->ctx->joinSql;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'allPropertiesOfAHeldObjectWithASetHookAreForgottenAfterAMethodWritingIt' => [
                'code' => '<?php
                    final class Ctx {
                        public ?string $y = null;

                        public ?string $x = null {
                            set(?string $value) {
                                $this->x = $value;
                                $this->y = null;
                            }
                        }
                    }

                    final class Holder {
                        public function __construct(public Ctx $ctx) {}

                        public function setX(): void { $this->ctx->x = "b"; }
                    }

                    function f(Holder $h): void {
                        $h->ctx->y = "a";
                        $h->setX();
                        $y = $h->ctx->y;
                        /** @psalm-check-type-exact $y = null|string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'allPropertiesOfAHeldObjectWithAMagicSetterAreForgottenAfterAMethodWritingOneOfThem' => [
                'code' => '<?php
                    final class Ctx {
                        public ?string $x = null;
                        public ?string $y = null;

                        /** @param mixed $value */
                        public function __set(string $name, $value): void { $this->y = null; }
                    }

                    final class Holder {
                        public function __construct(public Ctx $ctx) {}

                        public function setX(): void { $this->ctx->x = "b"; }
                    }

                    function f(Holder $h): void {
                        $h->ctx->y = "a";
                        $h->setX();
                        $y = $h->ctx->y;
                        /** @psalm-check-type-exact $y = null|string */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedPropertyReadOnAnotherObjectInASubclassStillHoldsTheSameObjectAfterACallWritesWhatItHolds' => [
                'code' => '<?php
                    class Item {}

                    final class TitledItem extends Item {
                        public string $title = "";
                    }

                    abstract class Control {
                        protected Item $item;

                        public function __construct() {
                            $this->item = new Item();
                        }

                        public function retitle(): void {
                            if ($this->item instanceof TitledItem) {
                                $this->item->title = "Hello";
                            }
                        }
                    }

                    final class Presenter extends Control {
                        public function copyTitle(Control $other): string {
                            if (!$other->item instanceof TitledItem) {
                                return "";
                            }

                            $other->retitle();

                            return $other->item->title;
                        }
                    }',
            ],
            'nullsafeCallOnAReceiverOfSeveralTypesKeepsWhatAPropertyMayHold' => [
                'code' => '<?php
                    final class RA {
                        public int|string $p = 0;
                        public int $other = 0;

                        public function reset(): void { $this->other = 0; }
                    }

                    final class RB {
                        public int|string $p = 0;

                        public function reset(): void { $this->p = 0; }
                    }

                    function f(RB|RA|null $x): void {
                        if ($x !== null && is_string($x->p)) {
                            $x?->reset();
                            $p = $x->p;
                            /** @psalm-check-type-exact $p = int|string */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
                'php_version' => '8.0',
            ],
            'propertyItemsOfAnotherObjectAreKeptAfterAMethodWritingThemOnAFreshReceiver' => [
                'code' => '<?php
                    final class W {
                        /** @var array<string, int> */
                        public array $items = [];

                        public function add(): void { $this->items["k"] = 1; }
                    }

                    final class Z {
                        /** @var array<string, int> */
                        public array $items = [];
                    }

                    function makeW(): W { return new W(); }

                    function f(Z $z): void {
                        if (isset($z->items["k"]) && $z->items["k"] === 5) {
                            makeW()->add();
                            $a = $z->items["k"];
                            /** @psalm-check-type-exact $a = 5 */
                        }
                    }',
            ],
            'offsetDependingOnAPropertyIsForgottenAfterAMethodWritingIt' => [
                'code' => '<?php
                    final class H {
                        public string $k = "a";

                        public function setK(): void { $this->k = "b"; }
                    }

                    /** @param array<string, int|null> $arr */
                    function f(H $h, array $arr): int {
                        if ($arr[$h->k] !== null) {
                            $h->setK();

                            if ($arr[$h->k] !== null) {
                                return 1;
                            }
                        }

                        return 0;
                    }',
            ],
            'propertyOfAPropertyIsForgottenAfterAMethodWritingIt' => [
                'code' => '<?php
                    class Bar {
                        public int $x = 0;
                    }

                    final class SubBar extends Bar {}

                    final class Foo {
                        public Bar $bar;

                        public function __construct() { $this->bar = new Bar(); }

                        public function setBarX(): void { $this->bar->x = 2; }
                    }

                    $foo = new Foo();
                    $foo->bar = new SubBar();
                    $foo->bar->x = 1;
                    $foo->setBarX();
                    $a = $foo->bar->x;
                    $b = $foo->bar;',
                'assertions' => [
                    '$a===' => 'int',
                    '$b===' => 'SubBar',
                ],
            ],
            'propertyOfAGenericReceiverKeepsItsTemplateTypesAfterAMethodWritingIt' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {
                        /** @var array{value: T} */
                        public array $items;

                        /** @param T $v */
                        public function __construct($v) { $this->items = ["value" => $v]; }

                        /** @param T $v */
                        public function setItem($v): void { $this->items["value"] = $v; }

                        /** @param T $v */
                        public function setProperty($v): void { $this->items = ["value" => $v]; }
                    }

                    /** @param Box<int> $box */
                    function item(Box $box): int {
                        $box->setItem(1);
                        return $box->items["value"];
                    }

                    /** @param Box<int> $box */
                    function property(Box $box): int {
                        $box->setProperty(1);
                        return $box->items["value"];
                    }',
            ],
            'propertyItemStaysBoundByReferenceAfterAMethodWritingAnotherItem' => [
                'code' => '<?php
                    final class Box {
                        /** @var array{a: int|string, b: int} */
                        public array $map = ["a" => 0, "b" => 0];

                        public function incB(): void { $this->map["b"]++; }
                    }

                    function f(Box $box): int {
                        $x =& $box->map["a"];
                        $box->incB();
                        $x = 3;
                        return $box->map["a"];
                    }',
            ],
            'propertyIsNotAssignedByAConstructorUnsettingAnItemOfIt' => [
                'code' => '<?php
                    final class Foo {
                        /** @var array<string, int> */
                        public array $map;

                        public function __construct() { unset($this->map["a"]); }
                    }

                    function f(Foo $foo): array {
                        if (!isset($foo->map)) {
                            return [];
                        }

                        return $foo->map;
                    }',
                'assertions' => [],
                'ignored_issues' => ['PropertyNotSetInConstructor'],
            ],
            'staticPropertyItemIsForgottenAfterAMethodUnsettingIt' => [
                'code' => '<?php
                    final class Foo {
                        /** @var array<string, int> */
                        public static array $map = [];

                        public static function unsetItem(): void { unset(self::$map["a"]); }
                    }

                    Foo::$map = ["a" => 1];
                    Foo::unsetItem();
                    $a = Foo::$map;',
                'assertions' => [
                    '$a===' => 'array<string, int>',
                ],
            ],
            'methodCallOnATemplateBoundedByAnotherTemplate' => [
                'code' => '<?php
                    interface Document {
                        public function total(): int;
                    }

                    /**
                     * @template TDocument of Document
                     * @template TDraft of TDocument
                     * @param TDraft $draft
                     */
                    function draftTotal($draft): int {
                        return $draft->total();
                    }',
            ],
            'methodOfAnInterfaceATemplateBoundedByAnotherTemplateWasNarrowedTo' => [
                'code' => '<?php
                    interface Document {
                        public function total(): int;
                    }

                    interface Sheet {
                        public function total(): int;
                    }

                    /**
                     * @template TDocument of Document
                     * @template TDraft of TDocument
                     * @param TDraft $draft
                     */
                    function draftCount($draft): int {
                        if ($draft instanceof Countable) {
                            return $draft->count() + $draft->total();
                        }

                        return 0;
                    }

                    /**
                     * @template TDocument of Document|Sheet
                     * @template TDraft of TDocument
                     * @param TDraft $draft
                     */
                    function unionDraftCount($draft): int {
                        if ($draft instanceof Countable) {
                            return $draft->count() + $draft->total();
                        }

                        return 0;
                    }',
            ],
            'methodOfAnInterfaceAnUnboundedTemplateIsIntersectedWith' => [
                'code' => '<?php
                    interface Sheet {
                        public function total(): int;
                    }

                    /**
                     * @template T
                     * @param T&Sheet $sheet
                     */
                    function total($sheet): int {
                        return $sheet->total();
                    }

                    /**
                     * @template T
                     * @template U of T
                     * @param U&Sheet $sheet
                     */
                    function nestedTotal($sheet): int {
                        return $sheet->total();
                    }

                    /**
                     * @template T of object
                     * @template U of Sheet
                     * @param T&U $sheet
                     */
                    function totalOfBoth($sheet): int {
                        return $sheet->total();
                    }',
            ],
            'methodOfAnInterfaceATemplateWithoutMethodsIsIntersectedWith' => [
                'code' => '<?php
                    interface Sheet {
                        public function total(): int;
                    }

                    /**
                     * @template T of iterable<int>
                     * @param T&Sheet $sheet
                     */
                    function totalOfIterable($sheet): int {
                        return $sheet->total();
                    }

                    /**
                     * @template T of callable(int):string
                     * @param T $sheet
                     */
                    function totalOfCallable($sheet): int {
                        return $sheet instanceof Sheet ? $sheet->total() + strlen($sheet->__invoke(1)) : 0;
                    }

                    /**
                     * @template T of callable-object(int):string
                     * @param T&Sheet $sheet
                     */
                    function totalOfCallableObject(object $sheet): int {
                        return $sheet->total() + strlen($sheet->__invoke(1));
                    }

                    /**
                     * @template T of object{count: int}
                     * @param T&Sheet $sheet
                     */
                    function totalOfShape(object $sheet): int {
                        return $sheet->total() + $sheet->count;
                    }',
            ],
            'methodOfAClassInTheUnionBoundOfAnIntersectedTemplate' => [
                'code' => '<?php
                    interface Sheet {}

                    interface A {
                        public function total(): int;
                    }

                    /**
                     * @template T of A|null
                     * @param T&Sheet $sheet
                     */
                    function ofNullable($sheet): int {
                        return $sheet->total();
                    }

                    /**
                     * @template T of A|false
                     * @template U of T
                     * @param U&Sheet $sheet
                     */
                    function ofFalsable($sheet): int {
                        return $sheet->total();
                    }',
            ],
            'methodOfEachClassInTheUnionBoundOfATemplateNextToOtherTypes' => [
                'code' => '<?php
                    interface Sheet {}

                    interface A {
                        public function total(): int;
                        /** @return static */
                        public function same(): static;
                    }

                    interface B {
                        public function total(): string;
                        /** @return static */
                        public function same(): static;
                    }

                    /**
                     * @template T of A|B
                     * @template N of A|null
                     * @param iterable<int>&T $iterable
                     * @param callable-object&T $callable
                     * @param object{a: int}&Sheet&T $shape
                     * @param Sheet&N $nullable
                     */
                    function f($iterable, $callable, $shape, $nullable): void {
                        $of_iterable = $iterable->total();
                        /** @psalm-check-type-exact $of_iterable = int|string */;
                        $of_callable = $callable->total();
                        /** @psalm-check-type-exact $of_callable = int|string */;
                        $of_shape = $shape->total();
                        /** @psalm-check-type-exact $of_shape = int|string */;
                        $of_nullable = $nullable->total();
                        /** @psalm-check-type-exact $of_nullable = int */;
                    }

                    /**
                     * @template U of A|null
                     * @template T of U
                     * @template V of A|int
                     * @template W of V
                     * @param Sheet&T $a
                     * @param T&Sheet $b
                     * @param Sheet&W $c
                     * @param W&Sheet $d
                     */
                    function ofNestedTemplates($a, $b, $c, $d): int {
                        return $a->total() + $b->total() + $c->total() + $d->total();
                    }

                    /**
                     * @template T of A|B
                     * @param T $t
                     * @return T
                     */
                    function same($t) {
                        return $t->same()->same();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodOfAnInterfaceIntersectedWithAnIterable' => [
                'code' => '<?php
                    interface Sheet {
                        public function total(): int;
                    }

                    /**
                     * @template T of iterable<int>
                     * @param iterable<int>&Sheet $a
                     * @param Sheet&iterable<int> $b
                     * @param Sheet&T $c
                     */
                    function f($a, $b, $c): int {
                        return $a->total() + $b->total() + $c->total();
                    }',
            ],
            'staticOfAnInterfaceIntersectedWithAnIterableIsIterable' => [
                'code' => '<?php
                    interface Sheet {
                        public function same(): static;
                    }

                    /**
                     * @param iterable<int>&Sheet $a
                     * @return iterable<int>&Sheet
                     */
                    function iterableFirst($a) {
                        return $a->same();
                    }

                    /**
                     * @param Sheet&iterable<int> $a
                     * @return Sheet&iterable<int>
                     */
                    function iterableLast($a) {
                        foreach ($a->same() as $i) {
                            echo $i + 1;
                        }

                        return $a->same();
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCallOnAnAssignmentIsEvaluatedOnceAndNarrowed' => [
                'code' => <<<'PHP'
                    <?php
                    final class Session {
                        public function has(string $key): bool {
                            return true;
                        }
                    }

                    final class Request {
                        public function getSession(): ?Session {
                            return null;
                        }
                    }

                    function check(Request $request): bool {
                        return ($session = $request->getSession())?->has('x') ?? false;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'nullsafeCallOnAnItemOfAnArrayAccessObjectIsNarrowed' => [
                'code' => <<<'PHP'
                    <?php
                    final class Pkg {
                        public function isPublic(): bool {
                            return true;
                        }
                    }

                    /** @implements ArrayAccess<string, Pkg> */
                    final class PkgList implements ArrayAccess {
                        #[\Override]
                        public function offsetExists(mixed $offset): bool {
                            return true;
                        }

                        #[\Override]
                        public function offsetGet(mixed $offset): ?Pkg {
                            return null;
                        }

                        #[\Override]
                        public function offsetSet(mixed $offset, mixed $value): void {}

                        #[\Override]
                        public function offsetUnset(mixed $offset): void {}
                    }

                    function check(PkgList $list): bool {
                        return $list['x']?->isPublic() ?? false;
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.2',
            ],
            'definedStaticPropertyGivenToAMethodOfAnUnknownClass' => [
                'code' => '<?php
                    class Holder {
                        public static int $count = 1;
                        public static ?int $maybe = null;
                    }

                    /** @param mixed $query */
                    function run($query): void {
                        $query->where(Holder::$count);
                        $query->where(Holder::$maybe);
                        $result = $query->where("x", Holder::$count);
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall', 'MixedAssignment'],
            ],
            'privateConstructorOfAParentWithCallStaticStillInitializesTheProperties' => [
                'code' => '<?php
                    class Base {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): ?string {
                            return null;
                        }

                        protected string $name;

                        private function __construct(string $name) {
                            $this->name = $name;
                        }
                    }

                    final class Child extends Base {}',
                'assertions' => [],
            ],
            'inaccessibleStaticMethodForwardedToCallStaticHasItsReturnType' => [
                'code' => '<?php
                    final class Factory {
                        private static function make(): int {
                            return 1;
                        }

                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): string {
                            return $name;
                        }
                    }

                    $made = Factory::make();',
                'assertions' => ['$made' => 'string'],
            ],
            'inaccessibleStaticMethodForwardedToAnInheritedCallStaticResolvesSelfToItsClass' => [
                'code' => '<?php
                    class Base {
                        /** @param list<mixed> $_arguments */
                        public static function __callStatic(string $name, array $_arguments): self {
                            return new self();
                        }
                    }

                    final class Child extends Base {
                        private static function make(): int {
                            return 1;
                        }
                    }

                    $made = Child::make();',
                'assertions' => ['$made===' => 'Base'],
            ],
            'inaccessibleStaticMethodForwardedToAnInheritedCallStaticResolvesStaticToTheCalledClass' => [
                'code' => '<?php
                    class Base {
                        /**
                         * @param list<mixed> $_arguments
                         * @return static
                         */
                        public static function __callStatic(string $name, array $_arguments) {
                            throw new Exception($name);
                        }
                    }

                    final class Child extends Base {
                        private static function make(): int {
                            return 1;
                        }
                    }

                    $made = Child::make();',
                'assertions' => ['$made===' => 'Child&static'],
            ],
            'staticCallOfInaccessibleMethodGoesToCallStatic' => [
                'code' => <<<'PHP'
                    <?php
                    final class Repository
                    {
                        /** @param array<mixed> $args */
                        public static function __callStatic(string $name, array $args): string
                        {
                            return $name;
                        }

                        protected function find(int $id): int
                        {
                            return $id;
                        }

                        private static function secret(): int
                        {
                            return 1;
                        }
                    }

                    Repository::find(1);
                    Repository::secret();
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'methodExistsOfAStringTypeThatMayBeAClassNameKeepsTheName' => [
                'code' => '<?php
                    /** @param mixed $handler */
                    function ofMixed($handler): void {
                        if (method_exists($handler, "boot")) {
                            $handler->boot();
                        }
                    }

                    /** @param array-key $handler */
                    function ofArrayKey($handler): void {
                        if (method_exists($handler, "boot")) {
                            /** @psalm-check-type-exact $handler = class-string */;
                        }
                    }

                    /** @param scalar $handler */
                    function ofScalar($handler): void {
                        if (method_exists($handler, "boot")) {
                            /** @psalm-check-type-exact $handler = class-string */;
                        }
                    }

                    /** @param int|string $handler */
                    function ofIntOrString($handler): void {
                        if (method_exists($handler, "boot")) {
                            /** @psalm-check-type-exact $handler = class-string */;
                        }
                    }

                    function ofString(string $handler): void {
                        if (method_exists($handler, "boot")) {
                            /** @psalm-check-type-exact $handler = class-string */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [
                    'MixedArgument',
                    'MixedArgumentTypeCoercion',
                    'ArgumentTypeCoercion',
                    'PossiblyInvalidArgument',
                ],
            ],
            'negatedMethodExistsOfABuiltinClassKeepsTheBranchPossible' => [
                'code' => '<?php
                    function f(DateTime $date): string {
                        if (!method_exists($date, "format")) {
                            return "no format";
                        }

                        return $date->format("c");
                    }',
                'assertions' => [],
            ],
            'negatedMethodExistsOfAClassInheritingTheMethodFromABuiltinClassKeepsTheBranchPossible' => [
                'code' => '<?php
                    final class MyDate extends DateTime {}

                    function f(MyDate $date): string {
                        if (!method_exists($date, "format")) {
                            return "no format";
                        }

                        return $date->format("c");
                    }',
                'assertions' => [],
            ],
            'negatedMethodExistsOfAnObjectWithTheMethodKeepsItsType' => [
                'code' => '<?php
                    abstract class Platform {
                        public function fold(): int {
                            return 1;
                        }
                    }

                    function getPlatform(): Platform {
                        throw new Exception();
                    }

                    $platform = getPlatform();

                    if (method_exists($platform, "fold")) {
                        throw new Exception();
                    }

                    $after = $platform;',
                'assertions' => ['$after' => 'Platform'],
                'ignored_issues' => ['RedundantCondition'],
            ],
            'negatedMethodExistsOfAnObjectWithoutTheMethodNarrowsNothing' => [
                'code' => '<?php
                    class A {}

                    function f(A $a): void {
                        if (!method_exists($a, "bar")) {
                            echo "no bar";
                        }
                    }',
            ],
            'methodExistsOfAnObjectOfAnUnknownClassMayFindTheMethod' => [
                'code' => '<?php
                    /** @return \\Missing\\Response */
                    function render() {
                        throw new Exception();
                    }

                    $r = render();
                    $with_method = null;
                    $callable = null;

                    if (method_exists($r, "withException")) {
                        $with_method = $r;
                    }

                    if (is_callable([$r, "send"])) {
                        $callable = $r;
                    }',
                'assertions' => [
                    '$with_method===' => 'Missing\\Response&object{withexception()}|null',
                    '$callable===' => 'Missing\\Response&object{send()}|null',
                ],
                'ignored_issues' => ['UndefinedDocblockClass'],
            ],
            'isCallableOfAnEnumWithCallMayFindTheMethod' => [
                'code' => '<?php
                    enum Magic {
                        case A;

                        public function __call(string $name, array $args): mixed {
                            return null;
                        }
                    }

                    function f(Magic $m): ?Magic {
                        if (is_callable([$m, "missing"])) {
                            return $m;
                        }

                        return null;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'negatedMethodExistsOfAnObjectOrAnotherType' => [
                'code' => '<?php
                    class A {
                        public function bar(): void {}
                    }

                    class B {}

                    function f(A|B $a): void {
                        if (!method_exists($a, "bar")) {
                            /** @psalm-check-type-exact $a = B */
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'negatedMethodExistsOfAnObjectType' => [
                'code' => '<?php
                    function f(object $a): void {
                        if (!method_exists($a, "bar")) {
                            echo "no bar";
                        }
                    }',
            ],
            'methodExistsAndIsCallableGuardTheMethodsTheyCheck' => [
                'code' => '<?php
                    class A {
                        public function getA(): A {
                            return $this;
                        }
                    }

                    function run(callable $callable): void {
                        $callable();
                    }

                    function of_a_call(A $a): void {
                        if (method_exists($a->getA(), "guarded")) {
                            $a->getA()->guarded();
                        }
                    }

                    function of_a_call_with_an_early_return(A $a): void {
                        if (!method_exists($a->getA(), "guarded")) {
                            return;
                        }

                        $a->getA()->guarded();
                    }

                    /** @param "on"|"off" $method */
                    function of_a_variable_name(A $a, string $method): void {
                        if (method_exists($a, $method)) {
                            $a->$method();
                            run([$a, $method]);
                        }
                    }

                    function of_a_pair(A $a): void {
                        $callable = [$a, "guarded"];

                        if (!is_callable($callable)) {
                            return;
                        }

                        run($callable);
                    }

                    function of_static_methods(): void {
                        if (is_callable("A::first")) {
                            A::first();
                        }

                        if (is_callable([A::class, "second"]) && rand(0, 1)) {
                            A::second();
                        }

                        if (!method_exists(A::class, "third")) {
                            return;
                        }

                        A::third();
                    }

                    class B {
                        public static function run(): void {
                            if (is_callable([static::class, "guarded"])) {
                                static::guarded();
                            }

                            if (is_callable("self::other")) {
                                self::other();
                            }
                        }
                    }

                    /** @param mixed $value */
                    function of_mixed($value): void {
                        if (method_exists((object) $value, "guarded")) {
                            ((object) $value)->guarded();
                        }
                    }',
            ],
            'methodExistsAndIsCallableGuardTheMethodOfARelatedClass' => [
                'code' => '<?php
                    interface I {}
                    class A {}
                    class Child extends A {}

                    trait ParentCaller {
                        public function get(): void {
                            if (method_exists(get_parent_class(self::class) ?: "", __FUNCTION__)) {
                                parent::get();
                            }
                        }
                    }

                    class UsesParentCaller extends A {
                        use ParentCaller;

                        public function run(): void {
                            if (is_callable([$this, "parent::run"])) {
                                parent::run();
                            }

                            if (is_callable([$this, "other"])) {
                                self::other();
                            }
                        }
                    }

                    function of_a_subclass(A $a): void {
                        if (method_exists(A::class, "guarded") && $a instanceof Child) {
                            $a->guarded();
                        }
                    }

                    function get_intersection(): I&A {
                        throw new Exception();
                    }

                    function of_an_intersection(): void {
                        if (method_exists(get_intersection(), "guarded")) {
                            get_intersection()->guarded();
                        }
                    }

                    function of_a_class_string(A $a): void {
                        $class = get_class($a);

                        if (is_callable([$class, "guarded"])) {
                            $a::guarded();
                        }
                    }

                    class Constraint {
                        public string $method = "";
                    }

                    function of_an_unknown_name(object $service, Constraint $constraint, string $suffix): void {
                        if (method_exists($service, $constraint->method)) {
                            $service->{$constraint->method}();
                        }

                        if (is_callable([$service, "set" . $suffix])) {
                            $service->{"set" . $suffix}();
                        }
                    }

                    /** @param array{object, string}|callable $callable */
                    function of_a_callable_that_may_be_an_array(array|callable $callable, object $o, string $m): void {
                        if (is_callable($callable)) {
                            $o->$m();
                        }
                    }

                    class Other {}

                    function of_the_same_name_on_another_object(A $a, Other $other): void {
                        if (is_callable([$a, "guarded"])) {
                            $other->guarded();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['ArgumentTypeCoercion'],
                'php_version' => '8.1',
            ],
            'staticReturnInheritedOrFromTheCallMapIsBoundToAPlainReceiver' => [
                'code' => '<?php
                    interface WithX {
                        /** @return static */
                        public function withX(int $x): static;
                    }

                    class Bag implements WithX {
                        public function withX(int $x): static {
                            return clone $this;
                        }
                    }

                    interface WithY {
                        /** @return static */
                        public function withY(int $y);
                    }

                    class Message implements WithY {
                        public function withY(int $y): self {
                            return clone $this;
                        }
                    }

                    class MyDate extends DateTime {}

                    function test(Bag $bag, Message $message, DateTime $date, MyDate $my_date): void {
                        $x = $bag->withX(1);
                        /** @psalm-check-type-exact $x = Bag */;
                        $y = $message->withY(1);
                        /** @psalm-check-type-exact $y = Message */;
                        $time = $date->setTime(1, 2);
                        /** @psalm-check-type-exact $time = DateTime */;
                        $zone = $my_date->setTimezone(new DateTimeZone("UTC"));
                        /** @psalm-check-type-exact $zone = MyDate */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingReturnType'],
                'php_version' => '8.0',
            ],
            'parentCallOfAStaticReturnTypeInAChildOfAGenericClass' => [
                'code' => '<?php
                    /** @template T */
                    abstract class Box {
                        public function same(): static {
                            return $this;
                        }
                    }

                    /** @extends Box<int> */
                    class IntBox extends Box {
                        public function same(): static {
                            return parent::same();
                        }
                    }

                    trait Chain {
                        public function chain(): static {
                            return parent::same();
                        }
                    }

                    /** @extends Box<string> */
                    class StringBox extends Box {
                        use Chain;
                    }',
                'assertions' => [],
            ],
            'selfStaticAndParentCallsKeepTheTypeArgumentsOfAStaticReturnType' => [
                'code' => '<?php
                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    class Collection {
                        /** @param array<TKey, TValue> $items */
                        public function __construct(array $items = []) {}

                        /**
                         * @template TMakeKey of array-key
                         * @template TMakeValue
                         * @param array<TMakeKey, TMakeValue> $items
                         * @return static<TMakeKey, TMakeValue>
                         */
                        public static function make(array $items = []): static {
                            /** @psalm-suppress UnsafeInstantiation */
                            return new static($items);
                        }

                        public function check(): void {
                            $self = self::make(["a" => 1]);
                            /** @psalm-check-type-exact $self = Collection<\'a\', 1>&static */;
                            $static = static::make(["a" => 1]);
                            /** @psalm-check-type-exact $static = Collection<\'a\', 1>&static */;
                        }
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     * @extends Collection<TKey, TValue>
                     */
                    class SubCollection extends Collection {
                        public function again(): void {
                            $parent = parent::make(["a" => 1]);
                            /** @psalm-check-type-exact $parent = SubCollection<\'a\', 1>&static */;
                        }
                    }',
                'assertions' => [],
            ],
            'staticOfAStaticMethodCalledThroughAnObjectHasNoTypeArgumentsOfTheObject' => [
                'code' => '<?php
                    /** @template T of object */
                    class Box {
                        /** @param T $v */
                        final public function __construct(public object $v) {}

                        /** @return static */
                        public static function make(): static {
                            /** @psalm-suppress UnsafeGenericInstantiation */
                            return new static(new stdClass());
                        }

                        /** @return static */
                        public function same(): static {
                            return $this;
                        }

                        public function check(): void {
                            $static = static::make();
                            /** @psalm-check-type-exact $static = Box&static */;
                            $this_static = $this::make();
                            /** @psalm-check-type-exact $this_static = Box&static */;
                        }
                    }

                    /**
                     * @param Box<DateTime> $b
                     * @param class-string<Box<DateTime>> $class
                     */
                    function build(Box $b, string $class): void {
                        $through_class = $b::make();
                        /** @psalm-check-type-exact $through_class = Box */;
                        $through_arrow = $b->make();
                        /** @psalm-check-type-exact $through_arrow = Box */;
                        $through_class_string = $class::make();
                        /** @psalm-check-type-exact $through_class_string = Box */;
                        $callable = $b->make(...);
                        /** @psalm-check-type-exact $callable = Closure():Box */;
                        $same = $b->same();
                        /** @psalm-check-type-exact $same = Box<DateTime> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticWithTypeArgumentsOfAStaticMethodCalledThroughAnObjectKeepsThem' => [
                'code' => '<?php
                    /** @template T */
                    class Coll {
                        /** @param list<T> $items */
                        final public function __construct(public array $items) {}

                        /**
                         * @template U
                         * @param list<U> $items
                         * @return static<U>
                         */
                        public static function make(array $items): static {
                            /** @psalm-suppress UnsafeGenericInstantiation */
                            return new static($items);
                        }
                    }

                    /** @extends Coll<int> */
                    final class Ints extends Coll {}

                    /** @param Coll<string> $typed */
                    function build(Coll $typed, Coll $raw, Ints $ints): void {
                        $from_typed = $typed::make([true]);
                        /** @psalm-check-type-exact $from_typed = Coll<true> */;
                        $from_raw = $raw->make([true]);
                        /** @psalm-check-type-exact $from_raw = Coll<true> */;
                        $from_ints = $ints::make([true]);
                        /** @psalm-check-type-exact $from_ints = Ints */;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MissingTypeArguments'],
                'php_version' => '8.1',
            ],
            'staticWithTypeArgumentsOfAParentIsMappedToTheTemplatesOfTheCalledClass' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @template V
                     */
                    class Coll {
                        /** @param array<K, V> $items */
                        final public function __construct(public array $items) {}

                        /**
                         * @template U
                         * @param list<U> $items
                         * @return static<int, U>
                         */
                        public static function make(array $items): static {
                            throw new Exception();
                        }
                    }

                    /**
                     * @template V
                     * @extends Coll<int, V>
                     */
                    final class Listed extends Coll {}

                    /**
                     * @param Listed<*> $raw
                     * @param Listed<string> $typed
                     */
                    function f(Listed $raw, Listed $typed): void {
                        $through_raw = $raw->make(["a"]);
                        $static_through_raw = $raw::make(["a"]);
                        $through_typed = $typed->make(["a"]);
                        $by_name = Listed::make(["a"]);
                        /** @psalm-check-type-exact $through_raw = Listed<"a"> */;
                        /** @psalm-check-type-exact $static_through_raw = Listed<"a"> */;
                        /** @psalm-check-type-exact $through_typed = Listed<"a"> */;
                        /** @psalm-check-type-exact $by_name = Listed<"a"> */;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticWithTypeArgumentsOfAParentIsMappedInAClosureOfTheMethodAndInItsThisOut' => [
                'code' => '<?php
                    /**
                     * @template K of array-key
                     * @template V
                     */
                    class Coll {
                        /** @param array<K, V> $items */
                        final public function __construct(public array $items) {}

                        /** @return static<int, string> */
                        public static function strings(): static { throw new Exception(); }

                        /** @psalm-this-out static<int, string> */
                        public function become(): void { throw new Exception(); }

                        /** @param callable(static<int, string>): void $_cb */
                        public function with(callable $_cb): void {}
                    }

                    /**
                     * @template V
                     * @extends Coll<int, V>
                     */
                    final class Listed extends Coll {}

                    /**
                     * @param Listed<*> $raw
                     * @param Listed<float> $typed
                     */
                    function f(Listed $raw, Listed $typed): void {
                        $a = $raw::strings(...);
                        /** @psalm-check-type-exact $a = Closure():Listed<string> */
                        $b = $raw->strings(...);
                        /** @psalm-check-type-exact $b = Closure():Listed<string> */
                        $typed->with(static function (Listed $l): void {
                            /** @psalm-check-type-exact $l = Listed<string> */
                        });
                        $raw->become();
                        /** @psalm-check-type-exact $raw = Listed<string> */
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticWithTypeArgumentsOfAParentIsKeptOnASubclassWithABoundedTemplate' => [
                'code' => '<?php
                    class Model {}

                    final class User extends Model {
                        public function name(): string { return "a"; }
                    }

                    /**
                     * @template TKey of array-key
                     * @template TValue
                     */
                    class Collection {
                        /** @param array<TKey, TValue> $items */
                        final public function __construct(public array $items) {}

                        /** @return static<int, static> */
                        public function chunk(): static { throw new Exception(); }

                        /** @return static<int, TKey> */
                        public function keys(): static { throw new Exception(); }

                        /** @return TValue */
                        public function first(): mixed { throw new Exception(); }
                    }

                    /**
                     * @template TKey of array-key
                     * @template TModel of Model
                     * @extends Collection<TKey, TModel>
                     * @psalm-api
                     */
                    class ModelCollection extends Collection {}

                    /** @param ModelCollection<string, User> $users */
                    function f(ModelCollection $users): void {
                        foreach ($users->chunk()->items as $chunk) {
                            echo $chunk->first()->name();
                        }
                        foreach ($users->keys()->items as $key) {
                            echo strlen($key);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticWithTypeArgumentsOfAParentWithAPurityTemplateIsMappedToTheTemplatesOfTheCalledClass' => [
                'code' => '<?php
                    /**
                     * @template V
                     * @psalm-purity-template P
                     */
                    class Lazy {
                        /** @param V $v */
                        final public function __construct(public mixed $v) {}

                        /**
                         * @template U
                         * @param U $_v
                         * @return static<U>
                         */
                        public static function make(mixed $_v): static { throw new Exception(); }
                    }

                    /**
                     * @template V
                     * @psalm-purity-template P
                     * @extends Lazy[P]<V>
                     */
                    final class SubLazy extends Lazy {}

                    /** @return SubLazy<string> */
                    function named(): SubLazy {
                        return SubLazy::make("a");
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticInTheParamsOfAStaticMethodCalledThroughAnObjectHasNoTypeArgumentsOfTheObject' => [
                'code' => '<?php
                    /** @template T of object */
                    final class FinalBox {
                        /** @param T $v */
                        public function __construct(public object $v) {}

                        /** @return static */
                        public static function make(): static {
                            throw new Exception();
                        }

                        /** @param static $other */
                        public static function merge(self $other): void {}
                    }

                    /** @param FinalBox<DateTime> $f */
                    function f(FinalBox $f): void {
                        $f::merge($f::make());
                        $f->merge($f->make());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'parentSelfAndStaticCallsReturnTheStaticTypeOfTheCallingClass' => [
                'code' => '<?php
                    abstract class Core {
                        public function instance(): static {
                            return $this;
                        }

                        public static function make(): static {
                            /** @psalm-suppress UnsafeInstantiation */
                            return new static();
                        }
                    }

                    class Child extends Core {
                        public function check(): void {
                            $this->parentInstance = parent::instance();
                            $this->parentStatic = parent::make();
                            $this->selfStatic = self::make();
                            $this->staticStatic = static::make();
                        }

                        /** @var mixed */
                        public $parentInstance;
                        /** @var mixed */
                        public $parentStatic;
                        /** @var mixed */
                        public $selfStatic;
                        /** @var mixed */
                        public $staticStatic;

                        public function parentInstanceReturn(): static {
                            return parent::instance();
                        }

                        public static function parentStaticReturn(): static {
                            return parent::make();
                        }
                    }',
                'assertions' => [],
            ],
            'mysqliGetWarningsMayReturnFalse' => [
                'code' => <<<'PHP'
                    <?php
                    function warnings(mysqli $link): void {
                        $object = $link->get_warnings();
                        $procedural = mysqli_get_warnings($link);

                        /** @psalm-check-type-exact $object = false|mysqli_warning */
                        /** @psalm-check-type-exact $procedural = false|mysqli_warning */
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'namedAncestorCallOnThisTakesTheTemplatesOfTheCallingClass' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @var T */
                        private mixed $value;

                        /** @param T $value */
                        public function __construct(mixed $value) { $this->value = $value; }

                        /** @return T */
                        public function get(): mixed { return $this->value; }

                        /**
                         * @template V
                         * @param V $value
                         * @return Box<V>
                         */
                        public static function of(mixed $value): Box { return new Box($value); }

                        /** @return T */
                        public function own(): mixed { return Box::get(); }
                    }

                    /**
                     * @template U
                     * @extends Box<U>
                     */
                    class ListBox extends Box {
                        /** @return U */
                        public function first(): mixed { return Box::get(); }
                    }

                    /** @extends ListBox<int> */
                    final class IntBox extends ListBox {
                        public function get(): int {
                            $box = Box::get();
                            /** @psalm-check-type-exact $box = int */;
                            $list = ListBox::get();
                            /** @psalm-check-type-exact $list = int */;
                            $static = Box::of("a");
                            /** @psalm-check-type-exact $static = Box<\'a\'> */;
                            $closure = Box::get(...);
                            /** @psalm-check-type-exact $closure = impure-Closure():int */;

                            return $box + $list;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'parentCallAsksTheReturnTypeProviderOfTheParent' => [
                'code' => '<?php
                    /** @extends PDOStatement<mixed> */
                    final class Statement extends PDOStatement {
                        public function next(): void {
                            $row = parent::fetch(PDO::FETCH_ASSOC);
                            /** @psalm-check-type-exact $row = array<string, null|resource|scalar>|false */;
                        }
                    }',
            ],
            'callNamingItsOwnClassKeepsTheStaticOfTheCallerInItsTemplates' => [
                'code' => '<?php
                    class A {
                        final public function __construct() {}

                        public static function make(): static { return new static(); }

                        public function fluent(): static { return $this; }

                        /**
                         * @template T
                         * @param T $value
                         * @return T
                         */
                        public static function id(mixed $value): mixed { return $value; }

                        /**
                         * @template T
                         * @param T $value
                         * @return array{T, static}
                         */
                        public static function pair(mixed $value): array { return [$value, new static()]; }

                        public function named(): static { return A::fluent(); }

                        public function given(): static { return A::id($this); }

                        public function givenInAPair(): static { return A::pair($this)[0]; }

                        public static function viaSelf(): static { return self::make(); }

                        public static function viaStatic(): static { return static::make(); }

                        public static function exact(): self {
                            $a = A::make();
                            /** @psalm-check-type-exact $a = A */;

                            return $a;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticCallOfAnAbstractMethod' => [
                'code' => '<?php
                    abstract class A {
                        abstract public static function name(): string;

                        public static function describe(): string { return static::name(); }
                    }

                    final class B extends A {
                        public static function name(): string { return "b"; }

                        public static function own(): string { return self::name() . B::name(); }
                    }

                    trait T {
                        abstract public function size(): int;

                        public function double(): int { return 2 * self::size(); }
                    }

                    final class C {
                        use T;

                        public function size(): int { return 1; }
                    }',
            ],
            'inheritedStaticCallInAConstructor' => [
                'code' => '<?php
                    class P {
                        protected static int $count = 0;

                        public static function register(): void { $local = 1; static::$count += $local; }
                    }

                    final class C extends P {
                        private int $id;

                        public function __construct() {
                            P::register();
                            parent::register();
                            $this->id = self::$count;
                        }

                        public function id(): int { return $this->id; }
                    }',
            ],
            'inheritedThisDocblockKeepsNativeStaticOfSubclass' => [
                'code' => '<?php
                    class Form {}

                    interface BuilderInterface {
                        /**
                         * @return $this
                         */
                        public function setCompound(): static;
                    }

                    class Builder implements BuilderInterface {
                        public function setCompound(): static {
                            return $this;
                        }
                    }

                    class FormBuilder extends Builder {
                        public function getForm(): Form {
                            return new Form();
                        }
                    }

                    $form = (new FormBuilder())->setCompound()->getForm();',
                'assertions' => ['$form' => 'Form'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedStaticDocblockKeepsNativeStaticOfSubclass' => [
                'code' => '<?php
                    class Form {}

                    interface BuilderInterface {
                        /**
                         * @return static
                         */
                        public function setCompound(): static;
                    }

                    class Builder implements BuilderInterface {
                        public function setCompound(): static {
                            return $this;
                        }
                    }

                    class FormBuilder extends Builder {
                        public function getForm(): Form {
                            return new Form();
                        }
                    }

                    $form = (new FormBuilder())->setCompound()->getForm();',
                'assertions' => ['$form' => 'Form'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'dateTimeInterfaceMicrosecond' => [
                'code' => '<?php
                    function asInterface(DateTimeInterface $date): DateTimeInterface {
                        return $date;
                    }
                    $result = asInterface(new DateTimeImmutable())->getMicrosecond();',
                'assertions' => ['$result' => 'int'],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'notInCallMapTest' => [
                'code' => '<?php
                    new DOMImplementation();',
            ],
            'classOfTheProjectNamedLikeABuiltinOneTakesItsOwnParams' => [
                'code' => '<?php
                    final class Normalizer {
                        public function normalize(array $arr): void {}
                    }

                    /** @param callable(array): void $f */
                    function takesCallable(callable $f): void {
                        $f([]);
                    }

                    $n = new Normalizer();
                    $n->normalize([]);
                    takesCallable([$n, "normalize"]);',
            ],
            'instanceCallOfClassNamedLikeABuiltinOneTakesItsOwnReturnType' => [
                'code' => '<?php
                    final class Normalizer {
                        public function normalize(array $arr): int { return count($arr); }
                    }

                    $r = (new Normalizer())->normalize([]);',
                'assertions' => [
                    '$r===' => 'int',
                ],
            ],
            'methodOfClassNamedLikeABuiltinOneInheritsTheDocblockOfItsInterface' => [
                'code' => '<?php
                    /** @param list<int> $l */
                    function takesList(array $l): int {
                        return count($l);
                    }

                    interface Comparing {
                        /** @param list<int> $a */
                        public function compare(array $a, string $b): int;
                    }

                    final class Collator implements Comparing {
                        #[Override]
                        public function compare(array $a, string $b): int {
                            return takesList($a);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'variadicMethodOfClassNamedLikeABuiltinOneCollectsNamedArguments' => [
                'code' => '<?php
                    final class SplFixedArray {
                        public function setSize(int ...$sizes): bool {
                            return $sizes !== [];
                        }
                    }

                    (new SplFixedArray())->setSize(a: 1, b: 2);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'assertionOfMethodOfClassNamedLikeABuiltinOneNarrowsAMixedArgument' => [
                'code' => '<?php
                    final class Collator {
                        /** @psalm-assert non-empty-string $s */
                        public function getSortKey(string $s): string {
                            if ($s === "") {
                                throw new Exception();
                            }

                            return $s;
                        }
                    }

                    $m = json_decode("\"a\"");
                    (new Collator())->getSortKey($m);',
                'assertions' => [
                    '$m===' => 'non-empty-string',
                ],
                'ignored_issues' => ['MixedArgument', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'mongoManagerCursorYieldsDocuments' => [
                'code' => '<?php
                    $manager = new MongoDB\Driver\Manager("mongodb://localhost");
                    $cursor = $manager->executeQuery("db.coll", new MongoDB\Driver\Query([]));
                    $items = $cursor->toArray();
                    if ($cursor instanceof MongoDB\Driver\Cursor) {
                        $key = $cursor->key();
                    }
                    $docs = $manager->executeCommand("admin", new MongoDB\Driver\Command(["ping" => 1]))->toArray();',
                'assertions' => [
                    '$cursor' => 'MongoDB\Driver\Cursor<array<array-key, mixed>|object>|MongoDB\Driver\CursorInterface<int, array<array-key, mixed>|object>',
                    '$items' => 'array<array-key, array<array-key, mixed>|object>',
                    '$key' => 'int|null',
                    '$docs' => 'array<array-key, array<array-key, mixed>|object>',
                ],
            ],
            'mongoBulkWriteInsertReturnsMixed' => [
                'code' => '<?php
                    $bulk = new MongoDB\Driver\BulkWrite();
                    $id = $bulk->insert(["username" => "bob"]);',
                'assertions' => [
                    '$id' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'mongoClientEncryptionStringAlgorithm' => [
                'code' => '<?php
                    $algorithm = MongoDB\Driver\ClientEncryption::ALGORITHM_STRING;
                    $queryType = MongoDB\Driver\ClientEncryption::QUERY_TYPE_PREFIX;',
                'assertions' => [
                    '$algorithm===' => "'String'",
                    '$queryType===' => "'prefix'",
                ],
            ],
            'mongoBinaryGetters' => [
                'code' => '<?php
                    $binary = new MongoDB\BSON\Binary("data", MongoDB\BSON\Binary::TYPE_GENERIC);
                    $data = $binary->getData();
                    $type = $binary->getType();
                    $vectorType = $binary->getVectorType();',
                'assertions' => [
                    '$binary' => 'MongoDB\BSON\Binary',
                    '$data' => 'string',
                    '$type' => 'int',
                    '$vectorType' => 'MongoDB\BSON\VectorType',
                ],
                'php_version' => '8.1',
            ],
            'mongoServerTypeConstants' => [
                'code' => '<?php
                    $type = MongoDB\Driver\Server::TYPE_RS_PRIMARY;
                    $standalone = MongoDB\Driver\Server::TYPE_STANDALONE;',
                'assertions' => [
                    '$type===' => '4',
                    '$standalone===' => '1',
                ],
            ],
            'mongoBulkWriteTakesNullableOptions' => [
                'code' => '<?php
                    $bulk = new MongoDB\Driver\BulkWrite();
                    $bulk->update(["age" => 10], ["age" => 11], null);
                    $bulk->delete(["age" => 10], null);',
                'assertions' => [],
            ],
            'mongoManagerReturnsAReadPreference' => [
                'code' => '<?php
                    $manager = new MongoDB\Driver\Manager("mongodb://localhost:27017");
                    $readPreference = $manager->getReadPreference();
                    $mode = $readPreference->getModeString();',
                'assertions' => [
                    '$readPreference' => 'MongoDB\Driver\ReadPreference',
                    '$mode' => 'string',
                ],
            ],
            'parentStaticCall' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public static function foo(){}
                    }

                    class B extends A {
                        /** @return void */
                        public static function bar(){
                            parent::foo();
                        }
                    }',
            ],
            'nonStaticInvocation' => [
                'code' => '<?php
                    class Foo {
                        public static function barBar(): void {}
                    }

                    (new Foo())->barBar();',
            ],
            'staticInvocation' => [
                'code' => '<?php
                    class A {
                        public static function fooFoo(): void {}
                    }

                    class B extends A {

                    }

                    B::fooFoo();',
            ],
            'staticCallOnVar' => [
                'code' => '<?php
                    class A {
                        public static function bar(): int {
                            return 5;
                        }
                    }
                    $foo = new A;
                    $b = $foo::bar();',
            ],
            'uppercasedSelf' => [
                'code' => '<?php
                    class X33{
                        public static function main(): void {
                            echo SELF::class . "\n";  // Class or interface SELF does not exist
                        }
                    }
                    X33::main();',
            ],
            'dateTimeImmutableStatic' => [
                'code' => '<?php
                    final class MyDate extends DateTimeImmutable {}

                    $today = new MyDate();
                    $yesterday = $today->sub(new DateInterval("P1D"));

                    $b = (new DateTimeImmutable())->modify("+3 hours");',
                'assertions' => [
                    '$yesterday' => 'MyDate',
                    '$b' => 'DateTimeImmutable',
                ],
            ],
            'magicCall' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    class A {
                        public function __call(string $method_name, array $args) : string {
                            return "hello";
                        }
                    }

                    $a = new A;
                    $s = $a->bar();',
                'assertions' => [
                    '$s' => 'string',
                ],
            ],
            'canBeCalledOnMagic' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    class A {
                      public function __call(string $method, array $args) {}
                    }

                    class B {}

                    $a = rand(0, 1) ? new A : new B;

                    $a->maybeUndefinedMethod();',
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedMethod'],
            ],
            'canBeCalledOnMagicWithMethod' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    class A {
                      public function __call(string $method, array $args) {}
                    }

                    class B {
                        public function bar() : void {}
                    }

                    $a = rand(0, 1) ? new A : new B;

                    $a->bar();',
                'assertions' => [],
            ],
            'invokeCorrectType' => [
                'code' => '<?php
                    class A {
                        public function __invoke(string $p): void {}
                    }

                    $q = new A;
                    $q("asda");',
            ],
            'domDocumentAppendChild' => [
                'code' => '<?php
                    $doc = new DOMDocument("1.0");
                    $node = $doc->createElement("foo");
                    if ($node instanceof DOMElement) {
                        $newnode = $doc->appendChild($node);
                        $newnode->setAttribute("bar", "baz");
                    }',
            ],
            'nonStaticSelfCall' => [
                'code' => '<?php
                    class A11 {
                        public function call() : self {
                            $result = self::method();
                            return $result;
                        }

                        public function method() : self {
                            return $this;
                        }
                    }
                    $x = new A11();
                    var_export($x->call());',
            ],
            'simpleXml' => [
                'code' => '<?php
                    $xml = new SimpleXMLElement("<a><b></b></a>");
                    $a = $xml->asXML();
                    $b = $xml->asXML("foo.xml");',
                'assertions' => [
                    '$a' => 'false|string',
                    '$b' => 'bool',
                ],
            ],
            'datetimeformatNotFalse' => [
                'code' => '<?php
                    $format = random_bytes(10);
                    $dt = new DateTime;
                    $formatted = $dt->format($format);
                    if (false !== $formatted) {}
                    function takesString(string $s) : void {}
                    takesString($formatted);',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' =>  '7.4',
            ],
            'domElement' => [
                'code' => '<?php
                    function foo(DOMElement $e) : ?string {
                        $a = $e->getElementsByTagName("bar");
                        $b = $a->item(0);
                        if (!$b) {
                            return null;
                        }
                        return $b->getAttribute("bat");
                    }',
            ],
            'domElementIteratorOrEmptyArray' => [
                'code' => '<?php
                    /** @param non-empty-string $XML */
                    function foo(string $XML) : void {
                        $dom = new DOMDocument();
                        $dom->loadXML($XML);

                        $elements = rand(0, 1) ? $dom->getElementsByTagName("bar") : [];
                        foreach ($elements as $element) {
                            $element->getElementsByTagName("bat");
                        }
                    }',
            ],
            'reflectionParameter' => [
                'code' => '<?php
                    function getTypeName(ReflectionParameter $parameter): string {
                        $type = $parameter->getType();

                        if ($type === null) {
                            return "mixed";
                        }

                        if ($type instanceof ReflectionUnionType) {
                            return "union";
                        }

                        if ($type instanceof ReflectionNamedType) {
                            return $type->getName();
                        }

                        throw new RuntimeException("unexpected type");
                    }',
                    'assertions' => [],
                    'ignored_issues' => [],
                    'php_version' =>  '8.0',
            ],
            'nativeMethodOfALaterPhpVersionTakesItsReflectedReturnTypeInAGuardedBranch' => [
                'code' => '<?php
                    function f(ReflectionClass $r): bool {
                        if (PHP_VERSION_ID >= 80100) {
                            $is_enum = $r->isEnum();
                            /** @psalm-check-type-exact $is_enum = bool */;

                            return $is_enum;
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'inheritedNativeMethodOfALaterPhpVersionTakesItsReflectedReturnTypeInAGuardedBranch' => [
                'code' => '<?php
                    /** @extends ReflectionClass<object> */
                    final class Ref extends ReflectionClass {}

                    function f(Ref $r): bool {
                        if (PHP_VERSION_ID >= 80100) {
                            $is_enum = $r->isEnum();
                            /** @psalm-check-type-exact $is_enum = bool */;

                            return $is_enum;
                        }

                        return false;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nativeMethodOfALaterPhpVersionTakesItsReflectedArrayReturnTypeInAGuardedBranch' => [
                'code' => '<?php
                    function f(ReflectionFunction $r): array {
                        if (PHP_VERSION_ID >= 80100) {
                            $used = $r->getClosureUsedVariables();
                            /** @psalm-check-type-exact $used = array<array-key, mixed> */;

                            return $used;
                        }

                        return [];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'PDOMethod' => [
                'code' => '<?php
                    function md5_and_reverse(string $string) : string {
                        return strrev(md5($string));
                    }

                    $db = new PDO("sqlite:sqlitedb");
                    $db->sqliteCreateFunction("md5rev", "md5_and_reverse", 1);',
                'assertions' => [],
                'ignored_issues' => ['WeakHash', 'DeprecatedMethod'],
            ],
            'dontConvertedMaybeMixedAfterCall' => [
                'code' => '<?php
                    class B {
                        public function foo() : void {}
                    }
                    /**
                     * @param array<B> $b
                     */
                    function foo(array $a, array $b) : void {
                        $c = array_merge($b, $a);

                        foreach ($c as $d) {
                            $d->foo();
                            if ($d instanceof B) {}
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedAssignment', 'MixedMethodCall'],
            ],
            'methodResolution' => [
                'code' => '<?php
                    interface ReturnsString {
                        public function getId(): string;
                    }

                    /**
                     * @param mixed $a
                     */
                    function foo(ReturnsString $user, $a): string {
                        strlen($user->getId());

                        (is_object($a) && method_exists($a, "getS")) ? (string)$a->GETS() : "";

                        return $user->getId();
                    }',
            ],
            'defineVariableCreatedInArgToMixed' => [
                'code' => '<?php
                    function bar($a) : void {
                        if ($a->foo($b = (int) "5")) {
                            echo $b;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall', 'MissingParamType'],
            ],
            'argumentsOfAMethodCallOnAMixedReceiverAreEvaluatedOnce' => [
                'code' => '<?php
                    /**
                     * @param mixed $m
                     * @return 1
                     */
                    function increment($m): int {
                        $i = 0;
                        $m->foo($i++);
                        return $i;
                    }

                    /**
                     * @param mixed $m
                     * @return 0|1
                     */
                    function nullsafe($m): int {
                        $i = 0;
                        $m?->foo($i++);
                        return $i;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall'],
                'php_version' => '8.0',
            ],
            'argumentsOfAMethodNamedByAVariableAreEvaluatedOnce' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @return 1 */
                    function f(A|B $a, string $name): int {
                        $i = 0;
                        $a->$name($i++);
                        return $i;
                    }

                    /**
                     * @template T of A|B
                     * @param T $a
                     * @return 1
                     */
                    function onTemplate($a, string $name): int {
                        $i = 0;
                        $a->$name($i++);
                        return $i;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'argumentsOfAMissingMethodOfSeveralReceiverTypesAreEvaluatedOnce' => [
                'code' => '<?php
                    final class A {}
                    final class B {}

                    /** @return 1 */
                    function f(A|B $a): int {
                        $i = 0;
                        $a->missing($i++);
                        return $i;
                    }

                    /**
                     * @param mixed $m
                     * @return 1
                     */
                    function mixedOrA($m, A $a): int {
                        $i = 0;
                        $receiver = rand(0, 1) ? $m : $a;
                        $receiver->missing($i++);
                        return $i;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMethod', 'PossiblyUndefinedMethod', 'MixedMethodCall', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'argumentsOfAMethodOfAReceiverWithAMixedTypeAreEvaluatedOnce' => [
                'code' => '<?php
                    final class Foo {
                        public function foo(int $x): void {}
                    }

                    /**
                     * @param mixed $m
                     * @return 1
                     */
                    function fooOrMixed(Foo $f, $m): int {
                        $i = 0;
                        $r = rand(0, 1) ? $f : $m;
                        $r->foo($i++);
                        return $i;
                    }

                    /**
                     * @param mixed $m
                     * @return 1
                     */
                    function mixedOrFoo(Foo $f, $m): int {
                        $i = 0;
                        $r = rand(0, 1) ? $m : $f;
                        $r->foo($i++);
                        return $i;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'argumentsOfAMethodOfAReceiverWithAClassWithoutTheMethodAreEvaluatedOnce' => [
                'code' => '<?php
                    final class Foo {
                        public function foo(int $x): void {}
                    }
                    final class Other {}

                    /** @return 1 */
                    function missingFirst(Other|Foo $r): int {
                        $i = 0;
                        $r->foo($i++);
                        return $i;
                    }

                    /** @return 1 */
                    function existingFirst(Foo|Other $r): int {
                        $i = 0;
                        $r->foo($i++);
                        return $i;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMethod', 'PossiblyUndefinedMethod'],
                'php_version' => '8.0',
            ],
            'argumentsOfAMagicMethodOfAReceiverWithAMixedTypeAreEvaluatedOnce' => [
                'code' => '<?php
                    /** @method void foo(int $x) */
                    final class Magic {
                        public function __call(string $name, array $arguments): void {}
                    }
                    final class Other {}

                    /**
                     * @param mixed $m
                     * @return 1
                     */
                    function magicOrMixed(Magic $magic, $m): int {
                        $i = 0;
                        $r = rand(0, 1) ? $magic : $m;
                        $r->foo($i++);
                        return $i;
                    }

                    /** @return 1 */
                    function magicOrOther(Magic|Other $r): int {
                        $i = 0;
                        $r->foo($i++);
                        return $i;
                    }

                    /** @return 1 */
                    function otherOrMagic(Other|Magic $r): int {
                        $i = 0;
                        $r->foo($i++);
                        return $i;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall', 'MixedAssignment', 'UndefinedMethod', 'PossiblyUndefinedMethod'],
                'php_version' => '8.0',
            ],
            'argumentsOfAMethodOfATemplateBoundedByAUnionAreEvaluatedOnce' => [
                'code' => '<?php
                    final class Foo {
                        public function foo(int $x): void {}
                    }
                    final class Other {}

                    /**
                     * @template T of Other|Foo
                     * @param T $r
                     * @return 1
                     */
                    function otherOrFoo($r): int {
                        $i = 0;
                        $r->foo($i++);
                        return $i;
                    }

                    /**
                     * @template T of Foo|Other
                     * @param T $r
                     * @return 1
                     */
                    function fooOrOther($r): int {
                        $i = 0;
                        $r->foo($i++);
                        return $i;
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedMethod', 'PossiblyUndefinedMethod'],
                'php_version' => '8.0',
            ],
            'argumentsOfAMethodOfAClosureOrInterfaceWithAMixedTypeAreEvaluatedOnce' => [
                'code' => '<?php
                    /** @method void foo(int $x) */
                    interface I {}

                    /**
                     * @param mixed $m
                     * @return 1
                     */
                    function closureOrMixed(Closure $c, $m): int {
                        $i = 0;
                        $r = rand(0, 1) ? $c : $m;
                        $r->__invoke($i++);
                        return $i;
                    }

                    /**
                     * @param mixed $m
                     * @return 1
                     */
                    function mixedOrClosureCall(Closure $c, $m): int {
                        $i = 0;
                        $r = rand(0, 1) ? $m : $c;
                        $r->call(new stdClass(), $i++);
                        return $i;
                    }

                    /**
                     * @param mixed $m
                     * @return 1
                     */
                    function mixedOrInterfaceMagic(I $magic, $m): int {
                        $i = 0;
                        $r = rand(0, 1) ? $m : $magic;
                        $r->foo($i++);
                        return $i;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall', 'MixedFunctionCall', 'MixedAssignment'],
                'php_version' => '8.0',
            ],
            'argumentsOfAMethodOfACallableOrObjectReceiverAreEvaluatedOnce' => [
                'code' => '<?php
                    final class Foo {
                        public function foo(int $x, int $v): void {
                            if ($x < 0) {
                                echo $v;
                            }
                        }
                    }

                    /**
                     * @param object $o
                     * @param callable $c
                     * @return 1
                     */
                    function objectOrCallable($o, $c): int {
                        $i = 0;
                        $r = rand(0, 1) ? $o : $c;
                        $r->foo($i++, $v = 1);
                        return $i + $v - 1;
                    }

                    /**
                     * @param Foo $f
                     * @param callable $c
                     * @return 1
                     */
                    function fooOrCallable(Foo $f, $c): int {
                        $j = 0;
                        $s = rand(0, 1) ? $f : $c;
                        $s->foo($j++, $w = 1);
                        return $j + $w - 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall', 'PossiblyInvalidMethodCall'],
                'php_version' => '8.0',
            ],
            'argumentsOfAMethodCallOnAClassThatMayExistAreEvaluatedOnce' => [
                'code' => '<?php
                    /** @return 0|1 */
                    function f(object $o): int {
                        $i = 0;
                        if (class_exists(Missing::class) && $o instanceof Missing) {
                            $o->foo($i++);
                        }
                        return $i;
                    }',
            ],
            'argumentsOfAMissingMagicMethodOrAMethodOfAMixedReceiverAreEvaluatedOnce' => [
                'code' => '<?php
                    /** @method void known() */
                    final class Magic {
                        public function __call(string $name, array $arguments): void {}
                    }

                    /**
                     * @param mixed $m
                     * @return 1
                     */
                    function f(Magic $magic, $m): int {
                        $i = 0;
                        $receiver = rand(0, 1) ? $magic : $m;
                        $receiver->unknown($i++);
                        return $i;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedMethodCall', 'MixedAssignment', 'UndefinedMagicMethod'],
            ],
            'parentInTheSignatureOfAnInheritedStaticMethodIsTheParentOfTheClassDeclaringIt' => [
                'code' => '<?php
                    class P {}

                    class Q extends P {
                        public static function make(): parent {
                            return new parent();
                        }

                        public static function eat(parent $p): void {
                            echo $p::class;
                        }
                    }

                    class R extends Q {}

                    /** @param callable(P): void $c */
                    function feed(callable $c): void {
                        $c(new P());
                    }

                    $made = R::make();
                    feed(R::eat(...));',
                'assertions' => [
                    '$made===' => 'P',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticForwardingCallOfAnOverriddenInstanceMethodFromAnInheritedConstructor' => [
                'code' => <<<'PHP'
                    <?php
                    abstract class Base {
                        public function __construct() {
                            static::init();
                        }

                        protected function init(): void {}
                    }

                    final class Child extends Base {
                        private int $p;

                        public function __construct() {
                            parent::__construct();
                        }

                        #[\Override]
                        protected function init(): void {
                            $this->p = 1;
                        }

                        public function get(): int {
                            return $this->p;
                        }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.3',
            ],
            'staticCallAfterMethodExists' => [
                'code' => '<?php
                    class A
                    {
                        protected static function existing() : string
                        {
                            return "hello";
                        }

                        protected static function foo() : string
                        {
                            if (!method_exists(static::class, "maybeExists")) {
                                return "hello";
                            }

                            self::maybeExists();

                            return static::existing();
                        }
                    }',
            ],
            'varSelfCall' => [
                'code' => '<?php
                    class Foo {
                        /** @var self */
                        public static $current;
                        public function bar() : void {}
                    }

                    Foo::$current->bar();',
            ],
            'pdoStatementSetFetchMode' => [
                'code' => '<?php
                    class A {
                        /** @var ?string */
                        public $a;
                    }
                    class B extends A {}

                    $db = new PDO("sqlite::memory:");
                    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
                    $stmt = $db->prepare("select \"a\" as a");
                    $stmt->setFetchMode(PDO::FETCH_CLASS, A::class);
                    $stmt2 = $db->prepare("select \"a\" as a");
                    $stmt2->setFetchMode(PDO::FETCH_ASSOC);
                    $stmt3 = $db->prepare("select \"a\" as a");
                    $stmt3->setFetchMode(PDO::ATTR_DEFAULT_FETCH_MODE);
                    $stmt->execute();
                    $stmt2->execute();
                    /** @psalm-suppress MixedAssignment */
                    $a = $stmt->fetch();
                    $b = $stmt->fetchAll();
                    $c = $stmt->fetch(PDO::FETCH_CLASS);
                    $d = $stmt->fetchAll(PDO::FETCH_CLASS);
                    $e = $stmt->fetchAll(PDO::FETCH_CLASS, B::class);
                    $f = $stmt->fetch(PDO::FETCH_ASSOC);
                    $g = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    /** @psalm-suppress MixedAssignment */
                    $h = $stmt2->fetch();
                    $i = $stmt2->fetchAll();
                    $j = $stmt2->fetch(PDO::FETCH_BOTH);
                    $k = $stmt2->fetchAll(PDO::FETCH_BOTH);
                    /** @psalm-suppress MixedAssignment */
                    $l = $stmt3->fetch();',
                'assertions' => [
                    '$a' => 'mixed',
                    '$b' => 'array<array-key, mixed>|false',
                    '$c' => 'false|object',
                    '$d' => 'list<object>',
                    '$e' => 'list<B>',
                    '$f' => 'array<string, null|resource|scalar>|false',
                    '$g' => 'list<array<string, null|resource|scalar>>',
                    '$h' => 'mixed',
                    '$i' => 'array<array-key, mixed>|false',
                    '$j' => 'array<array-key, null|resource|scalar>|false',
                    '$k' => 'list<array<array-key, null|resource|scalar>>',
                    '$l' => 'mixed',
                ],
            ],
            'pdoStatementSetFetchModeClassPropsLate' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE, Foo::class);
                    }',
            ],
            'pdoStatementSetFetchModeClassPropsLateWithConstructorArgs' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE, Foo::class, [1]);
                    }',
            ],
            'pdoStatementSetFetchModeClassSerialize' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_CLASS | PDO::FETCH_SERIALIZE, Foo::class);
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedConstant'],
            ],
            'pdoStatementSetFetchModeClassNullConstructorArgs' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_CLASS, Foo::class, null);
                    }',
            ],
            'pdoStatementSetFetchModeClassType' => [
                'code' => '<?php
                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_CLASS | PDO::FETCH_CLASSTYPE);
                    }',
            ],
            'pdoStatementSetFetchModeClassTypePropsLate' => [
                'code' => '<?php
                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_CLASS | PDO::FETCH_CLASSTYPE | PDO::FETCH_PROPS_LATE);
                    }',
            ],
            'pdoStatementSetFetchModeColumnGroup' => [
                'code' => '<?php
                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_COLUMN | PDO::FETCH_GROUP, 1);
                    }',
            ],
            'pdoStatementSetFetchModeColumnUnique' => [
                'code' => '<?php
                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_COLUMN | PDO::FETCH_UNIQUE, 1);
                    }',
            ],
            'pdoStatementSetFetchModeIntoGroup' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_INTO | PDO::FETCH_GROUP, new Foo());
                    }',
            ],
            'pdoStatementSetFetchModePhp85FlagValues' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(8 | 256, Foo::class); // FETCH_CLASS | FETCH_PROPS_LATE
                        $stmt->setFetchMode(8 | 128); // FETCH_CLASS | FETCH_CLASSTYPE
                        $stmt->setFetchMode(7 | 64, 1); // FETCH_COLUMN | FETCH_UNIQUE
                    }',
            ],
            'pdoStatementSetFetchModeSimpleModes' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_NUM);
                        $stmt->setFetchMode(PDO::FETCH_COLUMN, 1);
                        $stmt->setFetchMode(PDO::FETCH_CLASS, Foo::class);
                        $stmt->setFetchMode(PDO::FETCH_CLASS, Foo::class, [1]);
                        $stmt->setFetchMode(PDO::FETCH_INTO, new Foo());
                    }',
            ],
            'pdoStatementFetchPropsLate' => [
                'code' => '<?php
                    final class Foo {}

                    /** @var PDOStatement<mixed> $stmt */
                    $row = $stmt->fetch(PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE);
                    $row_php85 = $stmt->fetch(8 | 256);
                    $objects = $stmt->fetchAll(PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE);
                    $foos = $stmt->fetchAll(PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE, Foo::class, [1]);
                    $groups = $stmt->fetchAll(PDO::FETCH_CLASS | PDO::FETCH_GROUP, Foo::class);',
                'assertions' => [
                    '$row===' => 'false|object',
                    '$row_php85===' => 'false|object',
                    '$objects===' => 'list<object>',
                    '$foos===' => 'list<Foo>',
                    '$groups===' => 'array<array-key, mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'datePeriodConstructor' => [
                'code' => '<?php
                    function foo(DateTime $d1, DateTime $d2) : void {
                        new DatePeriod(
                            $d1,
                            DateInterval::createFromDateString("1 month"),
                            $d2
                        );
                    }',
            ],
            'isCallableOfANonPublicMethodIsNotKnown' => [
                'code' => '<?php
                    final class Job {
                        protected function handle(): void {}
                        private function secret(): void {}
                        public function run(): void {
                            $this->handle();
                            $this->secret();
                        }
                    }

                    final class Task {
                        public function handle(): void {}
                    }

                    trait Handles {
                        public function handle(): void {}
                    }

                    final class Hidden {
                        use Handles { handle as private; }
                        public function run(): void {
                            $this->handle();
                        }
                    }

                    class Base {
                        protected function handle(): void {}
                    }

                    final class Child extends Base {
                        public function run(): void {
                            $this->handle();
                        }
                    }

                    function dispatch(Job $job, Hidden $hidden, Child $child): void {
                        if (!is_callable([$job, "handle"])) {
                            $job->run();
                        }
                        if (is_callable([$job, "secret"])) {
                            echo "callable";
                        }
                        if (!is_callable([$hidden, "handle"])) {
                            $hidden->run();
                        }
                        if (!is_callable([$child, "handle"])) {
                            $child->run();
                        }
                    }

                    function dispatchAny(Job|Task $worker): void {
                        if (is_callable([$worker, "handle"])) {
                            /** @psalm-check-type-exact $worker = Job|Task */;
                        } else {
                            /** @psalm-check-type-exact $worker = Job */;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'methodExistsDoesntExhaustMemory' => [
                'code' => '<?php
                    class C {}

                    function f(C $c): void {
                        method_exists($c, \'a\') ? $c->a() : [];
                        method_exists($c, \'b\') ? $c->b() : [];
                        method_exists($c, \'c\') ? $c->c() : [];
                        method_exists($c, \'d\') ? $c->d() : [];
                        method_exists($c, \'e\') ? $c->e() : [];
                        method_exists($c, \'f\') ? $c->f() : [];
                        method_exists($c, \'g\') ? $c->g() : [];
                        method_exists($c, \'h\') ? $c->h() : [];
                        method_exists($c, \'i\') ? $c->i() : [];
                    }',
            ],
            'callMethodAfterCheckingExistence' => [
                'code' => '<?php
                    class A {}

                    function foo(A $a) : void {
                        if (method_exists($a, "bar")) {
                            /** @psalm-suppress MixedArgument */
                            echo $a->bar();
                        }
                    }',
            ],
            'callMethodAfterCheckingExistenceInClosure' => [
                'code' => '<?php
                    class A {}

                    function foo(A $a) : void {
                        if (method_exists($a, "bar")) {
                            (function() use ($a) : void {
                                /** @psalm-suppress MixedArgument */
                                echo $a->bar();
                            })();

                        }
                    }',
            ],
            'callManyMethodsAfterCheckingExistence' => [
                'code' => '<?php
                    function foo(object $object) : void {
                        if (!method_exists($object, "foo")) {
                            return;
                        }
                        if (!method_exists($object, "bar")) {
                            return;
                        }
                        $object->foo();
                        $object->bar();
                    }',
            ],
            'callManyMethodsAfterCheckingExistenceChained' => [
                'code' => '<?php
                    function foo(object $object) : void {
                        if (method_exists($object, "foo") && method_exists($object, "bar")) {
                            $object->foo();
                            $object->bar();
                        }
                    }',
            ],
            'callManyMethodsOnKnownObjectAfterCheckingExistenceChained' => [
                'code' => '<?php
                    class A {}
                    function foo(A $object) : void {
                        if (method_exists($object, "foo") && method_exists($object, "bar")) {
                            $object->foo();
                            $object->bar();
                        }
                    }',
            ],
            'staticCallOnAnObjectAfterCheckingExistence' => [
                'code' => '<?php
                    class A {
                        public function onThis(): void {
                            if (method_exists($this, "bar")) {
                                static::bar();
                                $this::bar();
                            }
                        }
                    }
                    class B {}

                    function inIf(A $a): void {
                        if (method_exists($a, "bar")) {
                            $a::BAR();
                        }
                    }

                    function afterReturn(A $a): void {
                        if (!method_exists($a, "Bar")) {
                            return;
                        }
                        $a::bar();
                    }

                    function ofUnion(A|B $a): void {
                        if (method_exists($a, "bar")) {
                            $a::bar();
                        }
                    }

                    function ofAnyObject(object $a): void {
                        if (method_exists($a, "bar")) {
                            $a::bar();
                            $closure = $a::bar(...);
                            /** @psalm-check-type-exact $closure = \Closure */;
                        }
                    }

                    function ofClosure(A $a): void {
                        if (method_exists($a, "bar")) {
                            $closure = $a::bar(...);
                            $closure();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'argumentsOfAStaticCallAfterCheckingExistenceAreAnalysedOnce' => [
                'code' => '<?php
                    class A {}

                    function foo(A $a): void {
                        $i = 0;
                        if (method_exists($a, "bar")) {
                            $a::bar($i++);
                            /** @psalm-check-type-exact $i = 1 */;
                        }
                    }',
            ],
            'staticCallAfterCheckingExistenceOnAClassWithSealedMethods' => [
                'code' => '<?php
                    /** @psalm-seal-methods */
                    class A {
                        public static function __callStatic(string $name, array $args): int {
                            return 1;
                        }
                    }

                    function foo(A $a): void {
                        if (method_exists($a, "bar")) {
                            $a::bar();
                        }
                    }',
            ],
            'staticCallOnAClassStringAfterCheckingExistence' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /** @param class-string<A> $a */
                    function inIf(string $a): void {
                        if (method_exists($a, "bar")) {
                            $a::BAR();
                        }
                        /** @psalm-check-type-exact $a = class-string<A> */;
                    }

                    /** @param class-string<A> $a */
                    function afterReturn(string $a): void {
                        if (!method_exists($a, "Bar")) {
                            return;
                        }
                        if (method_exists($a, "baz")) {
                            $a::baz();
                        }
                        $a::bar();
                    }

                    /** @param class-string<A>|class-string<B> $a */
                    function ofUnion(string $a): void {
                        if (method_exists($a, "bar")) {
                            $a::bar();
                        }
                    }

                    function ofGetClass(A $a): void {
                        $class = get_class($a);
                        if (method_exists($class, "bar")) {
                            $class::bar();
                        }
                        if (method_exists($a, "baz")) {
                            get_class($a)::baz();
                        }
                    }',
            ],
            'callOnATemplateAfterCheckingExistence' => [
                'code' => '<?php
                    class A {}
                    class B {}

                    /**
                     * @template T of A
                     * @param T $a
                     * @param class-string<T> $class
                     * @return T
                     */
                    function ofOneClass(A $a, string $class): A {
                        if (method_exists($class, "bar")) {
                            $class::bar();
                        }
                        if (method_exists($a, "bar")) {
                            $a->bar();
                            $a::bar();
                            return $a;
                        }
                        return $a;
                    }

                    /**
                     * @template T of A|B
                     * @param T $a
                     * @param class-string<T> $class
                     * @return class-string<T>
                     */
                    function ofTwoClasses(object $a, string $class): string {
                        if (method_exists($a, "bar")) {
                            $a->bar();
                            $a::bar();
                        }
                        if (method_exists($class, "bar")) {
                            $class::bar();
                            return $class;
                        }
                        return $class;
                    }

                    /**
                     * @template T of object
                     * @param T $a
                     */
                    function ofAnyObject(object $a): void {
                        if (method_exists($a, "bar")) {
                            $a->bar();
                            $a::bar();
                        }
                    }',
            ],
            'narrowToASubclassAfterCheckingExistence' => [
                'code' => '<?php
                    class A {}
                    class WithMethod extends A {
                        public static function bar(): void {}
                    }
                    class WithoutMethod extends A {}

                    function ofObject(A $a): void {
                        if (!method_exists($a, "bar")) {
                            return;
                        }
                        if ($a instanceof WithMethod) {
                            $a->bar();
                        }
                        if ($a instanceof WithoutMethod) {
                            $a->bar();
                        }
                    }

                    /** @param class-string<A> $a */
                    function ofClassString(string $a): void {
                        if (!method_exists($a, "bar")) {
                            return;
                        }
                        if (is_a($a, WithMethod::class, true)) {
                            $a::bar();
                        }
                        if (is_a($a, WithoutMethod::class, true)) {
                            $a::bar();
                        }
                        if ($a === WithMethod::class) {
                            $a::bar();
                        }
                    }',
            ],
            'narrowATemplatedClassAfterCheckingExistence' => [
                'code' => '<?php
                    /** @template T */
                    class G {
                        /** @var list<T> */
                        public array $list = [];
                    }
                    /** @extends G<int> */
                    class GInt extends G {}

                    /** @param G<int> $g */
                    function ofObject(G $g): void {
                        if (method_exists($g, "bar") && $g instanceof GInt) {
                            $g->bar();
                            $g::bar();
                        }
                    }

                    /** @param class-string<G<int>> $g */
                    function ofClassString(string $g): void {
                        if (method_exists($g, "bar") && is_a($g, GInt::class, true)) {
                            $g::bar();
                        }
                    }

                    /**
                     * @template T of G<int>
                     * @param T $g
                     */
                    function ofTemplate(G $g): void {
                        if (method_exists($g, "bar") && $g instanceof GInt) {
                            $g->bar();
                            $g::bar();
                        }
                    }',
            ],
            'narrowToAnInterfaceAfterCheckingExistence' => [
                'code' => '<?php
                    class A {}
                    interface I {}

                    function ofObject(A $a): void {
                        if (method_exists($a, "bar") && $a instanceof I) {
                            $a->bar();
                            $a::bar();
                        }
                    }

                    /** @param class-string<A> $a */
                    function ofClassString(string $a): void {
                        if (method_exists($a, "bar") && is_a($a, I::class, true)) {
                            $a::bar();
                        }
                    }',
            ],
            'narrowAnyObjectAfterCheckingExistence' => [
                'code' => '<?php
                    class A {}

                    function foo(object $a): void {
                        if (method_exists($a, "bar") && $a instanceof A) {
                            $a->bar();
                            $a::bar();
                        }
                    }',
            ],
            'narrowATemplateOfAnyObjectAfterCheckingExistence' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @template T of object
                     * @param T $a
                     */
                    function foo(object $a): void {
                        if (method_exists($a, "bar") && $a instanceof A) {
                            $a->bar();
                            $a::bar();
                        }
                    }',
            ],
            'excludeASubclassAfterCheckingExistence' => [
                'code' => '<?php
                    class A {}
                    class WithoutMethod extends A {}

                    function ofObject(A $a): void {
                        if (method_exists($a, "bar") && !$a instanceof WithoutMethod) {
                            $a->bar();
                        }
                    }

                    /**
                     * @template T of A
                     * @param T $a
                     */
                    function ofTemplate(A $a): void {
                        if (method_exists($a, "bar") && !$a instanceof WithoutMethod) {
                            $a->bar();
                        }
                    }',
            ],
            'compareWithASubclassAfterCheckingExistence' => [
                'code' => '<?php
                    class A {}
                    class WithoutMethod extends A {}

                    function foo(A $a, WithoutMethod $b): void {
                        if (method_exists($a, "bar") && $a === $b) {
                            $a->bar();
                            $b->bar();
                        }
                    }',
            ],
            'narrowToAFinalClassWithMagicStaticCallsAfterCheckingCallability' => [
                'code' => '<?php
                    class A {}
                    final class Magic extends A {
                        public static function __callStatic(string $name, array $arguments): void {}
                    }

                    function ofObject(A $a): void {
                        if (is_callable([$a, "bar"]) && $a instanceof Magic) {
                            $a::bar();
                        }
                    }

                    /** @param class-string<A> $a */
                    function ofClassString(string $a): void {
                        if (is_callable([$a, "bar"]) && is_a($a, Magic::class, true)) {
                            $a::bar();
                        }
                    }',
            ],
            'staticCallOnAClassStringOfNestedTemplatesAfterCheckingExistence' => [
                'code' => '<?php
                    class A {}

                    /** @template T of A */
                    class Box {
                        /**
                         * @template U of T
                         * @param class-string<U> $a
                         */
                        public function foo(string $a): void {
                            if (method_exists($a, "bar")) {
                                $a::bar();
                            }
                        }
                    }',
            ],
            'staticCallAfterCheckingExistenceOnAClassFinalByDocblock' => [
                'code' => '<?php
                    class A {}
                    /** @final */
                    class DocFinal extends A {}

                    function ofObject(DocFinal $a): void {
                        if (method_exists($a, "bar")) {
                            $a::bar();
                        }
                    }

                    /** @param class-string<A> $a */
                    function narrowed(string $a): void {
                        if (method_exists($a, "bar") && is_a($a, DocFinal::class, true)) {
                            $a::bar();
                        }
                    }',
            ],
            'staticCallOnGetClassOfAnIntersection' => [
                'code' => '<?php
                    class A {}
                    interface I {
                        public static function bar(): int;
                    }

                    /** @param A&I $a */
                    function foo(A $a): int {
                        return get_class($a)::bar();
                    }',
            ],
            'staticCallOnGetClassOfAMissingClass' => [
                'code' => '<?php
                    function ofVariable(Missing $e): void {
                        $class = get_class($e);
                        $class::boot(strlen("a"));
                        $class::boot(...);
                    }

                    function ofCall(Missing $e): void {
                        get_class($e)::boot();
                    }

                    function ofInstanceof(object $e): void {
                        if ($e instanceof Missing) {
                            get_class($e)::boot();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass'],
                'php_version' => '8.1',
            ],
            'staticCallOnGetClassOfAMissingClassOrAKnownClassString' => [
                'code' => '<?php
                    class A {
                        public static function boot(): void {}
                    }

                    function f(Missing $e, bool $b): void {
                        $class = $b ? get_class($e) : A::class;
                        $class::boot();
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass'],
            ],
            'staticCallOnGetClassOfAMissingClassGuardedByClassExists' => [
                'code' => '<?php
                    function f(object $e): void {
                        if (class_exists(Missing::class) && $e instanceof Missing) {
                            $class = get_class($e);
                            $class::boot();
                        }
                    }',
            ],
            'staticCallOnGetClassOfAnIntersectionWithAMissingClass' => [
                'code' => '<?php
                    class A {
                        public static function bar(): int { return 1; }
                    }

                    function declared(Missing&A $a): int {
                        return get_class($a)::bar();
                    }

                    function unknown(Missing&A $a): void {
                        get_class($a)::boot();
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedClass'],
                'php_version' => '8.1',
            ],
            'staticCallOnGetClassOfATraitType' => [
                'code' => '<?php
                    trait T {
                        public static function bar(): int { return 1; }
                    }

                    /** @param T $t */
                    function f(object $t): int {
                        return get_class($t)::bar();
                    }',
                'assertions' => [],
                'ignored_issues' => ['UndefinedDocblockClass'],
            ],
            'preserveMethodExistsType' => [
                'code' => '<?php
                    /**
                     * @param class-string $foo
                     */
                    function foo(string $foo): string {
                        if (!method_exists($foo, "something")) {
                            return "";
                        }

                        return $foo;
                    }',
            ],
            'methodDoesNotExistOnClass' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @param class-string<A> $foo
                     */
                    function foo(string $foo): string {
                        if (!method_exists($foo, "something")) {
                            return "";
                        }

                        return $foo;
                    }',
            ],
            'pdoStatementFetchColumn' => [
                'code' => '<?php
                    /** @return scalar|null|resource|false */
                    function fetch_column() {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetch(PDO::FETCH_COLUMN);
                    }',
            ],
            'pdoErrorInfoReturnsItsCallMapShape' => [
                'code' => '<?php
                    $pdo = new PDO("sqlite::memory:");
                    $info = $pdo->errorInfo();',
                'assertions' => [
                    '$info===' => 'array{0: null|string, 1: int|null, 2: null|string, 3?: mixed, 4?: mixed}',
                ],
            ],
            'simpleXmlElementGetNamespacesReturnsItsCallMapType' => [
                'code' => '<?php
                    $xml = new SimpleXMLElement("<a/>");
                    $namespaces = $xml->getNamespaces(true);',
                'assertions' => [
                    '$namespaces===' => 'array<string, string>',
                ],
            ],
            'simpleXmlElementGetDocNamespacesReturnsItsCallMapType' => [
                'code' => '<?php
                    $xml = new SimpleXMLElement("<a/>");
                    $namespaces = $xml->getDocNamespaces(true);',
                'assertions' => [
                    '$namespaces===' => 'array<string, string>|false',
                ],
            ],
            'callMapMethodsThatFailCanReturnFalse' => [
                'code' => '<?php
                    function path(DirectoryIterator $file): string {
                        $path = $file->getRealPath();
                        return $path === false ? "dangling link" : $path;
                    }

                    function signature(Phar $phar): string {
                        $signature = $phar->getSignature();
                        return $signature === false ? "not signed" : $signature["hash"];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'uncheckedFalseOfACallMapMethodIsNotReported' => [
                'code' => '<?php
                    function path(DirectoryIterator $file): string {
                        return $file->getRealPath();
                    }

                    function signature(Phar $phar): string {
                        return $phar->getSignature()["hash"];
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.4',
            ],
            'pdoStatementFetchAllColumn' => [
                'code' => '<?php
                    /** @return list<scalar|null|resource> */
                    function fetch_column() {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetchAll(PDO::FETCH_COLUMN);
                    }',
            ],
            'pdoStatementFetchKeyPair' => [
                'code' => '<?php
                    /** @return array<array-key,scalar|null|resource>|false */
                    function fetch_column() {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetch(PDO::FETCH_KEY_PAIR);
                    }',
            ],
            'pdoStatementFetchAllKeyPair' => [
                'code' => '<?php
                    /** @return array<array-key,scalar|null|resource> */
                    function fetch_column() {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetchAll(PDO::FETCH_KEY_PAIR);
                    }',
            ],
            'pdoStatementFetchAssoc' => [
                'code' => '<?php
                    /** @return array<string,null|scalar|resource>|false */
                    function fetch_assoc() {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetch(PDO::FETCH_ASSOC);
                    }',
            ],
            'pdoStatementFetchAllAssoc' => [
                'code' => '<?php
                    /** @return list<array<string,null|scalar|resource>> */
                    function fetch_assoc() : array {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetchAll(PDO::FETCH_ASSOC);
                    }',
            ],
            'pdoStatementFetchBoth' => [
                'code' => '<?php
                    /** @return array<null|scalar|resource>|false */
                    function fetch_both() {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetch(PDO::FETCH_BOTH);
                    }',
            ],
            'pdoStatementFetchAllBoth' => [
                'code' => '<?php
                    /** @return list<array<null|scalar|resource>> */
                    function fetch_both() : array {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetchAll(PDO::FETCH_BOTH);
                    }',
            ],
            'pdoStatementFetchBound' => [
                'code' => '<?php
                    /** @return bool */
                    function fetch_both() : bool {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetch(PDO::FETCH_BOUND);
                    }',
            ],
            'pdoStatementFetchAllBound' => [
                'code' => '<?php
                    /** @return list<bool> */
                    function fetch_both() : array {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetchAll(PDO::FETCH_BOUND);
                    }',
            ],
            'pdoStatementFetchClass' => [
                'code' => '<?php
                    /** @return object|false */
                    function fetch_class() {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetch(PDO::FETCH_CLASS);
                    }',
            ],
            'pdoStatementFetchAllClass' => [
                'code' => '<?php
                    /** @return list<object> */
                    function fetch_class() : array {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetchAll(PDO::FETCH_CLASS);
                    }',
            ],
            'pdoStatementFetchAllNamedClass' => [
                'code' => '<?php
                    class Foo {}

                    /** @return list<Foo> */
                    function fetch_class() : array {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetchAll(PDO::FETCH_CLASS, Foo::class);
                    }',
            ],
            'pdoStatementFetchLazy' => [
                'code' => '<?php
                    /** @return object|false */
                    function fetch_lazy() {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetch(PDO::FETCH_LAZY);
                    }',
            ],
            'pdoStatementFetchNamed' => [
                'code' => '<?php
                    /** @return array<string,scalar|null|resource|list<scalar|null|resource>>|false */
                    function fetch_named() {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetch(PDO::FETCH_NAMED);
                    }',
            ],
            'pdoStatementFetchAllNamed' => [
                'code' => '<?php
                    /** @return list<array<string,scalar|null|resource|list<scalar|null|resource>>> */
                    function fetch_named() : array {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetchAll(PDO::FETCH_NAMED);
                    }',
            ],
            'pdoStatementFetchNum' => [
                'code' => '<?php
                    /** @return list<null|scalar|resource>|false */
                    function fetch_named() {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetch(PDO::FETCH_NUM);
                    }',
            ],
            'pdoStatementFetchAllNum' => [
                'code' => '<?php
                    /** @return list<list<null|scalar|resource>> */
                    function fetch_named() : array {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetchAll(PDO::FETCH_NUM);
                    }',
            ],
            'pdoStatementFetchObj' => [
                'code' => '<?php
                    /** @return stdClass|false */
                    function fetch_named() {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetch(PDO::FETCH_OBJ);
                    }',
            ],
            'pdoStatementFetchAllObj' => [
                'code' => '<?php
                    /** @return list<stdClass> */
                    function fetch_named() : array {
                        $p = new PDO("sqlite::memory:");
                        $sth = $p->prepare("SELECT 1");
                        $sth->execute();
                        return $sth->fetchAll(PDO::FETCH_OBJ);
                    }',
            ],
            'pdoGetAttributeOfAnAttributePdoAnswersItself' => [
                'code' => '<?php
                    $pdo = new PDO("sqlite::memory:");
                    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                    $errmode = $pdo->getAttribute(PDO::ATTR_ERRMODE);
                    $case = $pdo->getAttribute(PDO::ATTR_CASE);
                    $nulls = $pdo->getAttribute(PDO::ATTR_ORACLE_NULLS);
                    $fetch_mode = $pdo->getAttribute(PDO::ATTR_DEFAULT_FETCH_MODE);
                    $persistent = $pdo->getAttribute(PDO::ATTR_PERSISTENT);
                    $statement_class = $pdo->getAttribute(PDO::ATTR_STATEMENT_CLASS);
                    $server_version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
                    $any = $pdo->getAttribute(random_int(0, 20));',
                'assertions' => [
                    '$driver===' => 'non-empty-string',
                    '$errmode===' => 'int<0, 2>',
                    '$case===' => 'int<0, 2>',
                    '$nulls===' => 'int<0, 2>',
                    '$fetch_mode===' => 'int',
                    '$persistent===' => 'bool',
                    '$statement_class===' => 'array<array-key, mixed>',
                    '$server_version===' => 'array<array-key, mixed>|bool|int|null|string',
                    '$any===' => 'array<array-key, mixed>|bool|int|null|string',
                ],
            ],
            'pdoGetAttributeDriverNameIsAString' => [
                'code' => '<?php
                    final class C {
                        private ?string $driver = null;
                        public function __construct(private \PDO $pdo) {}
                        public function driver(): string {
                            return $this->driver ??= $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'pdoStatementFetchedValuesCanBeLobResources' => [
                'code' => '<?php
                    function read(\PDOStatement $stmt): string {
                        $rows = $stmt->fetchAll(\PDO::FETCH_NUM);
                        $data = $rows[0][0] ?? "";
                        return is_resource($data) ? (string) stream_get_contents($data) : (string) $data;
                    }

                    function f(\PDOStatement $stmt): void {
                        $num = $stmt->fetchAll(\PDO::FETCH_NUM);
                        $assoc = $stmt->fetch(\PDO::FETCH_ASSOC);
                        $column = $stmt->fetch(\PDO::FETCH_COLUMN);
                        $named = $stmt->fetch(\PDO::FETCH_NAMED);
                        $pairs = $stmt->fetchAll(\PDO::FETCH_KEY_PAIR);
                        $pair = $stmt->fetch(\PDO::FETCH_KEY_PAIR);
                        /** @psalm-check-type-exact $num = list<list<null|resource|scalar>> */
                        /** @psalm-check-type-exact $assoc = array<string, null|resource|scalar>|false */
                        /** @psalm-check-type-exact $column = false|null|resource|scalar */
                        /** @psalm-check-type-exact $named = array<string, list<null|resource|scalar>|null|resource|scalar>|false */
                        /** @psalm-check-type-exact $pairs = array<array-key, null|resource|scalar> */
                        /** @psalm-check-type-exact $pair = array<array-key, null|resource|scalar>|false */
                    }',
            ],
            'dateTimeSecondArg' => [
                'code' => '<?php
                    $date = new DateTime("now", new DateTimeZone("Pacific/Nauru"));
                    echo $date->format("Y-m-d H:i:sP") . "\n";',
            ],
            'noCrashOnGetClassMethodCallWithNull' => [
                'code' => '<?php
                    class User {
                        /**
                         * @psalm-suppress NullArgument
                         */
                        public function give(): void{
                            $model = null;
                            $class = \get_class($model);
                            $class::foo();
                        }
                    }',
            ],
            'unknownMethodCallWithProperty' => [
                'code' => '<?php
                    class A {
                        private string $b = "c";

                        public function passesByRef(object $a): void {
                            /** @psalm-suppress MixedMethodCall */
                            $a->passedByRef($this->b);
                        }
                    }',
            ],
            'maybeNotTooManyArgumentsToInstance' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(int $a): void {}
                    }

                    class B {
                        public function fooFoo(int $a, string $s): void {}
                    }

                    (rand(0, 1) ? new A : new B)->fooFoo(5, "dfd");',
            ],
            'argumentsAMethodOfAnotherMemberOfAnIntersectionTakes' => [
                'code' => '<?php
                    interface I {
                        public function fooFoo(): void;
                    }

                    interface J {
                        public function fooFoo(int $a = 0): void;
                    }

                    /**
                     * @param I&J $a
                     * @param J&I $b
                     */
                    function f(object $a, object $b): void {
                        $a->fooFoo(5);
                        $b->fooFoo(5);
                    }',
            ],
            'protectedMethodOfANativeClassCalledByAChild' => [
                'code' => '<?php
                    /** @extends SplMinHeap<int> */
                    final class Heap extends SplMinHeap {
                        public function order(int $a, int $b): int {
                            return $this->compare($a, $b);
                        }
                    }

                    /** @param SplPriorityQueue<int, int> $queue */
                    function f(SplPriorityQueue $queue): int {
                        return $queue->compare(1, 2);
                    }',
                'assertions' => [],
                'ignored_issues' => ['ImmutableDependency'],
            ],
            'interfaceMethodCallCheck' => [
                'code' => '<?php
                    interface A {
                        function foo() : void;
                    }

                    interface B extends A {
                        function foo(string $a = "") : void;
                    }

                    class C implements B {
                        public function foo(string $a = "") : void {}
                    }

                    function takesWithoutArguments(A $a) : void {
                        if ($a instanceof B) {
                           $a->foo("");
                        }
                    }

                    takesWithoutArguments(new C);',
            ],
            'getterAutomagicAssertion' => [
                'code' => '<?php
                    class A {
                        /** @var string|null */
                        public $a;

                        /** @return string|null */
                        final public function getA() {
                            return $this->a;
                        }
                    }

                    $a = new A();

                    if ($a->getA() !== null) {
                        echo strlen($a->getA());
                    }',
            ],
            'ignorePossiblyNull' => [
                'code' => '<?php
                    class Foo {
                        protected ?string $type = null;

                        public function prepend(array $arr) : string {
                            return $this->getType();
                        }

                        /**
                         * @psalm-ignore-nullable-return
                         */
                        public function getType() : ?string
                        {
                            return $this->type;
                        }
                    }',
            ],
            'ignoredNullsOfSeveralBranchesStayIgnored' => [
                'code' => '<?php
                    /** @psalm-ignore-nullable-return */
                    function maybeName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function branches(bool $c): int {
                        if ($c) {
                            $name = maybeName();
                        } else {
                            $name = maybeName();
                        }
                        return strlen($name);
                    }

                    function branchWithoutNull(bool $c): int {
                        $name = "b";
                        if ($c) {
                            $name = maybeName();
                        }
                        return strlen($name);
                    }

                    function ternary(bool $c): int {
                        return strlen($c ? maybeName() : "b") + strlen($c ? maybeName() : maybeName());
                    }

                    function loop(): int {
                        $name = maybeName();
                        while (rand(0, 1)) {
                            echo strlen($name);
                            $name = maybeName();
                        }
                        return strlen($name);
                    }

                    function checked(): int {
                        $name = maybeName();
                        if ($name === null) {
                            echo "none";
                        }
                        return strlen($name);
                    }',
            ],
            'ignoredFalsesOfSeveralBranchesStayIgnored' => [
                'code' => '<?php
                    /** @psalm-ignore-falsable-return */
                    function maybeName(): string|false {
                        return rand(0, 1) ? "a" : false;
                    }

                    function branches(bool $c): int {
                        $name = maybeName();
                        if ($c) {
                            $name = maybeName();
                        }
                        return strlen($name);
                    }

                    function branchWithoutFalse(bool $c): int {
                        $name = "b";
                        if ($c) {
                            $name = maybeName();
                        }
                        return strlen($name);
                    }

                    function checked(): int {
                        $name = maybeName();
                        if ($name === false) {
                            echo "none";
                        }
                        return strlen($name);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'ignoredNullOfAYieldedPromiseStaysIgnored' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @psalm-yield T
                     */
                    interface Promise {}

                    /**
                     * @return ?Promise<string>
                     * @psalm-ignore-nullable-return
                     */
                    function maybePromise() {
                        return null;
                    }

                    function f(): Generator {
                        $name = yield maybePromise();
                        echo strlen($name);
                    }',
            ],
            'ignoredNullReplacingANullStaysIgnored' => [
                'code' => '<?php
                    /** @psalm-ignore-nullable-return */
                    function maybeName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function replaced(?string $name): int {
                        if ($name === null) {
                            $name = maybeName();
                        }
                        return strlen($name);
                    }

                    function replacedInACondition(?string $name): int {
                        if ($name === null || strlen($name) > 5) {
                            $name = maybeName();
                        }
                        return strlen($name);
                    }',
            ],
            'abstractMethodExistsOnChild' => [
                'code' => '<?php
                    abstract class Foo {}

                    abstract class FooChild extends Foo {}

                    abstract class AbstractTestCase {
                        abstract public function createFoo(): Foo;
                    }

                    abstract class AbstractChildTestCase extends AbstractTestCase {
                        abstract public function createFoo(): FooChild;

                        public function testFoo(): FooChild {
                            return $this->createFoo();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '7.4',
            ],
            'pdoQueryTwoArgs' => [
                'code' => '<?php
                    $pdo = new PDO("test");
                    $pdo->query("SELECT * FROM projects", PDO::FETCH_NAMED);',
            ],
            'pdoQueryFetchModeArgs' => [
                'code' => '<?php
                    class Foo {}

                    function f(PDO $pdo): void {
                        $pdo->query("a", PDO::FETCH_CLASS, Foo::class);
                        $pdo->query("a", PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE, Foo::class, [1]);
                        $pdo->query("a", PDO::FETCH_COLUMN, 1);
                    }',
            ],
            'unchainedInferredMutationFreeMethodCallMemoize' => [
                'code' => '<?php
                    class SomeClass {
                        private ?int $int;

                        public function __construct() {
                            $this->int = 1;
                        }

                        /**
                         * @psalm-mutation-free
                         */
                        public function getInt(): ?int {
                            return $this->int;
                        }
                    }

                    function printInt(int $int): void {
                        echo $int;
                    }

                    $obj = new SomeClass();

                    if ($obj->getInt() !== null) {
                        printInt($obj->getInt());
                    }',
            ],
            'unchainedInferredInferredFinalMutationFreeMethodCallMemoize' => [
                'code' => '<?php
                    class SomeClass {
                        private ?int $int;

                        public function __construct() {
                            $this->int = 1;
                        }

                        final public function getInt(): ?int {
                            return $this->int;
                        }
                    }

                    function printInt(int $int): void {
                        echo $int;
                    }

                    $obj = new SomeClass();

                    if ($obj->getInt() !== null) {
                        printInt($obj->getInt());
                    }',
            ],
            'privateInferredMutationFreeMethodCallMemoize' => [
                'code' => '<?php
                    class PropertyClass {
                        public function test() : void {
                            echo "test";
                        }
                    }
                    class SomeClass {
                        private ?PropertyClass $property = null;

                        private function getProperty(): ?PropertyClass {
                            return $this->property;
                        }

                        public function test(int $int): void {
                            if ($this->getProperty() !== null) {
                                $this->getProperty()->test();
                            }
                        }
                    }',
            ],
            'privateMethodOfTheCallingClassOnAnObjectOfASubclass' => [
                'code' => <<<'PHP'
                    <?php
                    abstract class Shape {
                        private function area(): int { return 1; }
                        private function me(): static { return $this; }

                        /** @return array{int, int, int, int, Square} */
                        public static function test(Square $square, SmallSquare $small): array {
                            return [
                                $square->area(),
                                $small->area(),
                                (fn() => $square->area())(),
                                $square->area(...)(),
                                $square->me(),
                            ];
                        }
                    }

                    class Square extends Shape {}
                    final class SmallSquare extends Square {}
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'privateMethodOfTheCallingClassWinsOverTheOneOfASubclass' => [
                'code' => <<<'PHP'
                    <?php
                    class Shape {
                        private function area(): int { return 1; }
                        private function name(): int { return 1; }
                        private static function count(): int { return 1; }

                        /** @return array{int, int, int} */
                        public static function test(Square $square): array {
                            return [$square->area(), $square->name(), $square->count()];
                        }
                    }

                    final class Square extends Shape {
                        private function area(): string { return "a"; }
                        public function name(): string { return $this->area(); }
                        public static function count(): string { return "a"; }
                    }
                    PHP,
            ],
            'privateStaticMethodOfTheCallingClassThroughASubclass' => [
                'code' => <<<'PHP'
                    <?php
                    class Shape {
                        private static function count(): int { return 1; }
                        /** @return static|null */
                        private static function find() { return null; }
                        private static function name(): int { return 1; }

                        /** @return array{int, int, int, ?Square, ?Square, ?Square, string} */
                        public static function test(Square $square): array {
                            return [
                                $square::count(),
                                Square::count(),
                                Square::count(...)(),
                                $square::find(),
                                Square::find(),
                                Square::find(...)(),
                                Square::name(),
                            ];
                        }
                    }

                    final class Square extends Shape {
                        public static function name(): string { return "a"; }
                    }
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticInAPrivateMethodOfTheCallingClassIsTheSubclass' => [
                'code' => <<<'PHP'
                    <?php
                    class Shape {
                        /** @param static $other */
                        private static function compare(self $other): void {}

                        /** @param callable(static): void $callback */
                        private static function each(callable $callback): void {}

                        /** @param callable(static): void $callback */
                        private function all(callable $callback): void {}

                        public static function test(Square $square): void {
                            Square::compare($square);
                            Square::each(function (Square $square): void {});
                            $square::each(function (Square $square): void {});
                            $square->all(function (Square $square): void {});
                        }
                    }

                    final class Square extends Shape {}
                    PHP,
            ],
            'privateStaticMethodOfAGenericCallingClassThroughAGenericSubclass' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T */
                    class Box {
                        /** @return ?T */
                        private static function find(): mixed { return null; }

                        /** @param SubBox<string> $box */
                        public static function test(SubBox $box): ?string { return $box::find(); }
                    }

                    /**
                     * @template T
                     * @extends Box<T>
                     */
                    final class SubBox extends Box {}
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticPropertyWrittenByAPrivateStaticMethodCalledThroughASubclass' => [
                'code' => <<<'PHP'
                    <?php
                    class Counter {
                        public static ?int $count = null;
                        private static function fill(): void { static::$count = 1; }

                        public static function test(): void {
                            SubCounter::$count = null;
                            SubCounter::fill();
                            if (SubCounter::$count !== null) {
                                echo SubCounter::$count;
                            }
                        }
                    }

                    final class SubCounter extends Counter {
                        public static ?int $count = null;
                    }
                    PHP,
            ],
            'privateMethodOfTheCallingClassWinsOverMagicMethods' => [
                'code' => <<<'PHP'
                    <?php
                    class Shape {
                        private function area(): int { return 1; }
                        private static function count(): int { return 1; }

                        /** @return array{int, int, int} */
                        public static function test(Square $square): array {
                            return [$square->area(), $square::count(), Square::count()];
                        }
                    }

                    final class Square extends Shape {
                        public function __call(string $name, array $args): string { return $name; }
                        public static function __callStatic(string $name, array $args): string { return $name; }
                    }
                    PHP,
            ],
            'privateTraitMethodOfTheCallingClassWinsOverTheOneOfASubclass' => [
                'code' => <<<'PHP'
                    <?php
                    trait HasArea {
                        private function area(): int { return 1; }
                        public function size(): int { return 1; }
                    }

                    class Shape {
                        use HasArea { size as private; }

                        /** @return array{int, int} */
                        public static function test(Square $square): array {
                            return [$square->area(), $square->size()];
                        }
                    }

                    final class Square extends Shape {
                        public function area(): string { return "a"; }
                        public function size(): string { return "a"; }
                    }
                    PHP,
            ],
            'privateMethodOfAGenericCallingClassOnAnObjectOfASubclass' => [
                'code' => <<<'PHP'
                    <?php
                    /** @template T */
                    abstract class Box {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}

                        /** @return T */
                        private function get(): mixed { return $this->value; }

                        public static function test(NameBox $box): string { return $box->get(); }
                    }

                    /** @extends Box<string> */
                    final class NameBox extends Box {}
                    PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'protectedMethodOfASubclassIsCalledFromTheParent' => [
                'code' => <<<'PHP'
                    <?php
                    class Shape {
                        protected function area(): ?int { return null; }

                        public static function test(Square $square): int { return $square->area(); }
                    }

                    final class Square extends Shape {
                        protected function area(): int { return 1; }
                    }
                    PHP,
            ],
            'inferredFinalMethod' => [
                'code' => '<?php
                    class PropertyClass {
                        public function test() : bool {
                            return true;
                        }
                    }

                    class MainClass {
                        private ?PropertyClass $property = null;

                        final public function getProperty(): ?PropertyClass {
                            return $this->property;
                        }
                    }

                    $main = new MainClass();

                    if ($main->getProperty() !== null && $main->getProperty()->test()) {}',
            ],
            'getterTypeInferring1' => [
                'code' => '<?php
                    class A {
                        /** @var int|string|null */
                        public $a;

                        /** @return int|string|null */
                        final public function getValue() {
                            return $this->a;
                        }
                    }

                    $a = new A();

                    if (is_string($a->getValue())) {
                        echo strlen($a->getValue());
                    }',
            ],
            'newSplObjectStorageLeavesItsTemplatesOpen' => [
                'code' => '<?php
                    $a = new SplObjectStorage();',
                'assertions' => [
                    '$a===' => 'SplObjectStorage<`_0:object, `_1:mixed>',
                ],
            ],
            'splObjectStorageAttachAcceptsValueTypeOrNothing' => [
                'code' => '<?php
                    /** @param SplObjectStorage<object, list<string>> $s */
                    function f(SplObjectStorage $s, object $o): void {
                        $s->attach($o, ["a"]);
                        $s->attach($o, null);
                        $s->attach($o);
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
            ],
            'splObjectStorageDataParamsAreNamedInfo' => [
                'code' => '<?php
                    /** @param SplObjectStorage<object, string> $s */
                    function f(SplObjectStorage $s, object $o): void {
                        $s->attach($o, info: "a");
                        $s->offsetSet($o, info: "b");
                        $s->setInfo(info: "c");
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '8.0',
            ],
            'splObjectStorageOverrideKeepsInfoParamName' => [
                'code' => '<?php
                    /**
                     * @extends SplObjectStorage<object, string>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class Storage extends SplObjectStorage {
                        /**
                         * @param string $info
                         * @psalm-capabilities read-props|write-this-props
                         */
                        public function setInfo($info): void {
                            parent::setInfo($info);
                        }

                        /**
                         * @param object $object
                         * @param string|null $info
                         * @psalm-capabilities read-props|write-this-props
                         */
                        public function offsetSet($object, $info = null): void {
                            parent::offsetSet($object, $info);
                        }
                    }',
            ],
            'allowIteratorToBeNull' => [
                'code' => '<?php
                    /**
                     * @return Iterator<string>
                     */
                    function buildIterator(int $size): Iterator {

                        $values = [];
                        for ($i = 0;  $i < $size; $i++) {
                           $values[] = "Item $i\n";
                        }

                        return new ArrayIterator($values);
                    }

                    $it = buildIterator(2);

                    if ($it->current() === null) {}',
            ],
            'inheritedStaticReturnType' => [
                'code' => '<?php
                    class P {
                        public function returnThis(): static {
                            return $this;
                        }

                        /** @return static */
                        public function docReturnThis(): static {
                            return $this;
                        }
                    }

                    class C extends P {}
                    final class D extends P {}

                    $z = (new C())->returnThis();
                    $y = (new C())->docReturnThis();
                    $chained = $z->returnThis();
                    $finalNative = (new D())->returnThis();
                    $finalDocblock = (new D())->docReturnThis();',
                'assertions' => [
                    '$z===' => 'C',
                    '$y===' => 'C',
                    '$chained===' => 'C',
                    '$finalNative===' => 'D',
                    '$finalDocblock===' => 'D',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'lateStaticReceiversKeepStatic' => [
                'code' => '<?php
                    class Bag {
                        public function fluent(): static {
                            return $this;
                        }

                        public function viaThis(): static {
                            return $this->fluent()->fluent();
                        }

                        public function viaClone(): static {
                            $copy = clone $this;
                            return $copy->fluent();
                        }

                        public function viaNewStatic(): static {
                            return (new static())->fluent();
                        }

                        /** @param static $other */
                        public function viaStaticParam($other): static {
                            return $other->fluent();
                        }

                        public function viaInstanceofStatic(object $other): static {
                            if ($other instanceof static) {
                                return $other->fluent();
                            }

                            return $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['UnsafeInstantiation'],
                'php_version' => '8.0',
            ],
            'staticCallOnALateStaticReceiverKeepsStatic' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class Bag {
                        public static function create(): static {
                            return new static();
                        }

                        public function viaThis(): static {
                            return $this::create();
                        }

                        /** @param static $other */
                        public function viaStaticParam($other): static {
                            return $other::create();
                        }

                        public function viaStaticKeyword(): static {
                            return static::create();
                        }

                        public function viaInstanceofStatic(object $other): static {
                            if ($other instanceof static) {
                                return $other::create();
                            }

                            return $this;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticOfCallOnIntersectionIsTheReceiver' => [
                'code' => '<?php
                    interface Revisionable {}
                    interface Translatable {
                        /** @return static */
                        public function getTranslation(string $l);
                    }

                    function f(Revisionable&Translatable $e): Revisionable&Translatable {
                        return $e->getTranslation("fr");
                    }

                    /** @var Revisionable&Translatable */
                    $e = null;
                    $t = $e->getTranslation("fr");',
                'assertions' => [
                    '$t===' => 'Revisionable&Translatable',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticOfCallOnObjectIsTheReceiverClass' => [
                'code' => '<?php
                    interface Translatable {
                        /** @return static */
                        public function getTranslation(string $l);
                    }

                    /** @var Translatable */
                    $e = null;
                    $t = $e->getTranslation("fr");',
                'assertions' => [
                    '$t===' => 'Translatable',
                ],
            ],
            'staticOfPureMethodIsTheReceiverThatExtendsTheDeclaringInterface' => [
                'code' => '<?php
                    interface Factory {
                        /** @psalm-pure */
                        public static function make(): static;
                    }
                    interface Widget extends Factory {}
                    abstract class Base implements Factory {}
                    abstract class Child extends Base {}

                    /** @var Widget $widget */
                    $from_object = $widget::make();
                    $from_instance_call = $widget->make();
                    /** @var class-string<Widget> $class */
                    $from_class_string = $class::make();
                    /** @var Child $child */
                    $from_subclass = $child::make();',
                'assertions' => [
                    '$from_object===' => 'Widget',
                    '$from_instance_call===' => 'Widget',
                    '$from_class_string===' => 'Widget',
                    '$from_subclass===' => 'Child',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticOfCallThroughAnEnumCaseIsTheEnum' => [
                'code' => '<?php
                    enum State {
                        case Off;
                        case On;

                        public static function turnOn(): static {
                            return self::On;
                        }
                    }

                    $state = State::Off;
                    $made = $state::turnOn();',
                'assertions' => [
                    '$made===' => 'State',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticOfCallOnObjectIsTheReceiverClassInCovariantPositions' => [
                'code' => '<?php
                    /** @template-covariant T */
                    final class Box {}

                    class Base {
                        /** @return Box<static> */
                        public function box() {
                            throw new Exception();
                        }

                        /** @return list<static> */
                        public function many() {
                            throw new Exception();
                        }

                        public function fluent(): static {
                            return $this;
                        }
                    }

                    /** @var Base */
                    $b = null;
                    /** @var ?Base */
                    $n = null;
                    $box = $b->box();
                    $many = $b->many();
                    $closure = $b->fluent(...);
                    $nullsafe = $n?->fluent();',
                'assertions' => [
                    '$box===' => 'Box<Base>',
                    '$many===' => 'list<Base>',
                    '$closure===' => 'Closure[impure]():Base',
                    '$nullsafe===' => 'Base|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticOfTheCallerPassedToATemplateOfAnotherObjectStaysTheCallers' => [
                'code' => '<?php
                    final class Container {
                        public static function getInstance(): self {
                            return new self();
                        }

                        /**
                         * @template T
                         * @param class-string<T> $class
                         * @return T
                         */
                        public function make(string $class) {
                            throw new Exception();
                        }
                    }

                    /** @template T */
                    final class Coll {
                        /**
                         * @template U
                         * @param callable(T): U $f
                         * @return Coll<U>
                         */
                        public function map(callable $f): Coll {
                            throw new Exception();
                        }
                    }

                    class Component {
                        final public function __construct() {}

                        public static function resolve(): static {
                            $made = Container::getInstance()->make(static::class);
                            /** @psalm-check-type-exact $made = Component&static */;
                            return $made;
                        }

                        /**
                         * @param Coll<int> $c
                         * @return Coll<static>
                         */
                        public function wrapAll(Coll $c): Coll {
                            $mapped = $c->map(fn(int $_i): static => new static());
                            /** @psalm-check-type-exact $mapped = Coll<Component&static> */;
                            return $mapped;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'staticOfCallOnObjectIsTheReceiverClassInAnInvariantTemplate' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    class Base {
                        /** @return Box<static> */
                        public function box() {
                            throw new Exception();
                        }
                    }

                    /** @var Base */
                    $b = null;
                    $box = $b->box();',
                'assertions' => [
                    '$box===' => 'Box<Base>',
                ],
            ],
            'staticIntersectionOnFinalReceiver' => [
                'code' => '<?php
                    /** @template T */
                    final class B {}

                    class P {
                        /** @return B<static>&static */
                        public function b() {
                            throw new Exception();
                        }
                    }

                    final class F extends P {}

                    $f = (new F())->b();',
                'assertions' => [
                    '$f===' => 'B<F>&F',
                ],
            ],
            'staticOnIntersectionReceiverWithFinalClass' => [
                'code' => '<?php
                    interface I {}
                    interface J {}

                    class P {
                        /** @return static&I */
                        public function si() {
                            throw new Exception();
                        }

                        /** @return static&J */
                        public function sj() {
                            throw new Exception();
                        }

                        /** @return static */
                        public function me() {
                            throw new Exception();
                        }
                    }

                    final class D extends P {}

                    $d = (new D())->si()->sj()->me();',
                'assertions' => [
                    '$d===' => 'J&I&D',
                ],
            ],
            'staticOfANewObjectSubstitutedIntoIntersection' => [
                'code' => '<?php
                    /** @template T */
                    final class B {
                        /** @return T&B<T> */
                        public function some() {
                            throw new Exception();
                        }
                    }

                    class P {
                        /** @return B<static>&static */
                        public function b() {
                            throw new Exception();
                        }
                    }

                    class C extends P {}

                    $t = (new C())->b()->some();',
                'assertions' => [
                    '$t===' => 'C&B<C>',
                ],
            ],
            'resolveFinalInParentCall' => [
                'code' => '<?php
                    abstract class A {
                        protected static function create() : static {
                            return new static();
                        }

                        final private function __construct() {}
                    }

                    final class B extends A {
                        public static function new() : self {
                            return parent::create();
                        }
                    }',
            ],
            'noCrashWhenCallingParent' => [
                'code' => '<?php
                    namespace FooBar;

                    class Datetime extends \DateTime
                    {
                        public static function createFromInterface(\DateTimeInterface $object): static
                        {
                            return parent::createFromInterface($object);
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedReturnStatement'],
                'php_version' => '8.0',
            ],
            'nullsafeShortCircuit' => [
                'code' => '<?php
                    interface Bar {
                        public function doBaz(): void;
                    }
                    interface Foo {
                        public function getBar(): Bar;
                    }
                    function fooOrNull(): ?Foo {
                        return null;
                    }
                    fooOrNull()?->getBar()->doBaz();',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainKeepsNullOnlyForTheShortCircuit' => [
                'code' => '<?php
                    abstract class C {
                        public int $id = 0;
                        abstract public function c(): int;
                        public static function done(): int {
                            return 1;
                        }
                    }
                    abstract class B {
                        public C $prop;
                        public ?C $nullableProp = null;
                        /** @return array{C} */
                        abstract public function items(): array;
                        /** @return array{C|null} */
                        abstract public function nullableItems(): array;
                        abstract public function next(): self;
                        abstract public function maybe(): ?C;
                        abstract public function c(): int;
                    }
                    abstract class A {
                        public B $bProp;
                        abstract public function b(): B;
                    }
                    function aOrNull(): ?A {
                        return null;
                    }

                    $a = aOrNull();
                    $viaExpression = aOrNull()?->b()->next()->c();
                    $viaVariable = $a?->b()->next()->c();
                    $viaProperty = $a?->bProp->next()->c();
                    $property = aOrNull()?->b()->prop->id;
                    $array = aOrNull()?->b()->items()[0]->c();
                    $static = aOrNull()?->b()->prop::done();
                    $nested = aOrNull()?->b()->maybe()?->c();
                    $coalesced = aOrNull()?->b()->nullableItems()[0]?->c() ?? 0;',
                'assertions' => [
                    '$viaExpression' => 'int|null',
                    '$viaVariable' => 'int|null',
                    '$viaProperty' => 'int|null',
                    '$property' => 'int|null',
                    '$array' => 'int|null',
                    '$static' => 'int|null',
                    '$nested' => 'int|null',
                    '$coalesced' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainWithSeveralHopsKeepsNullOnlyForTheShortCircuitBeforeACallWithArguments' => [
                'code' => '<?php
                    abstract class C {
                        abstract public function c(): int;
                    }
                    abstract class B {
                        public ?B $next = null;
                        abstract public function with(int $x): self;
                        abstract public function c(int $x): C;
                    }
                    abstract class A {
                        public ?B $b = null;
                    }
                    function aOrNull(): ?A {
                        return null;
                    }

                    $a = aOrNull();
                    $twoHops = $a?->b?->with(1)->c(2)->c();
                    $threeHops = $a?->b?->next?->with(1)->c(2)->c();
                    $severalCallsWithArguments = $a?->b?->with(1)->with(2)->c(3)->c();
                    $hopAfterTheCall = $a?->b?->with(1)->next?->c(2)->c();',
                'assertions' => [
                    '$twoHops' => 'int|null',
                    '$threeHops' => 'int|null',
                    '$severalCallsWithArguments' => 'int|null',
                    '$hopAfterTheCall' => 'int|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainKeepsShortCircuitNullInsideIssetEmptyAndCoalesce' => [
                'code' => '<?php
                    abstract class C {
                        public int $id = 0;
                        abstract public function c(): int;
                    }
                    abstract class B {
                        public C $prop;
                        public ?C $nullableProp = null;
                        public bool $flag = true;
                        /** @return array{C|null} */
                        abstract public function nullableItems(): array;
                    }
                    abstract class A {
                        abstract public function b(): B;
                    }
                    function aOrNull(): ?A {
                        return null;
                    }

                    $empty = empty(aOrNull()?->b()->prop);
                    $emptyFlag = empty(aOrNull()?->b()->flag);
                    $isset = isset(aOrNull()?->b()->nullableItems()[0]->id);
                    $coalesced = aOrNull()?->b()->prop?->c() ?? 0;
                    $coalescedFlag = aOrNull()?->b()->flag ?? true;
                    $coalescedProperty = aOrNull()?->b()->nullableProp->id ?? 0;',
                'assertions' => [
                    '$empty' => 'bool',
                    '$emptyFlag' => 'bool',
                    '$isset' => 'bool',
                    '$coalesced' => 'int',
                    '$coalescedFlag' => 'bool',
                    '$coalescedProperty' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeOnNonNullableReceiverNeverShortCircuits' => [
                'code' => '<?php
                    abstract class C {
                        abstract public function c(): int;
                    }
                    abstract class B {
                        public C $prop;
                        abstract public function next(): self;
                        abstract public function c(): int;
                    }
                    abstract class A {
                        abstract public function b(): B;
                        public function viaThis(): int {
                            return $this?->b()->c();
                        }
                    }
                    function a(): A {
                        throw new Exception();
                    }
                    function guarded(?A $a): int {
                        if ($a === null) {
                            return 0;
                        }

                        return $a?->b()->c();
                    }

                    $a = a();
                    $viaVariable = $a?->b()->c();
                    $viaExpression = a()?->b()->c();
                    $consecutive = $a?->b()?->next()->c();
                    $property = $a?->b()?->prop->c();
                    $coalesced = a()?->b()->prop->c() ?? 0;',
                'assertions' => [
                    '$viaVariable' => 'int',
                    '$viaExpression' => 'int',
                    '$consecutive' => 'int',
                    '$property' => 'int',
                    '$coalesced' => 'int',
                ],
                'ignored_issues' => ['RedundantCondition', 'TypeDoesNotContainNull'],
                'php_version' => '8.0',
            ],
            'nullsafeChainStateIsRecomputedInLoop' => [
                'code' => '<?php
                    abstract class C {
                        abstract public function c(): int;
                    }
                    abstract class B {
                        /** @return array{C} */
                        abstract public function items(): array;
                    }
                    abstract class A {
                        abstract public function b(): B;
                    }
                    function a(): A {
                        throw new Exception();
                    }

                    $a = a();
                    $last = null;
                    $fallback = null;
                    for ($i = 0; $i < 2; $i++) {
                        $last = $a?->b()->items()[0]->c();
                        $fallback = $a?->b()->items()[0]->c() ?? 0;
                        $a = rand(0, 1) ? a() : null;
                    }',
                'assertions' => [
                    '$last' => 'int|null',
                    '$fallback' => 'int',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainNormalizesNullWithNever' => [
                'code' => '<?php
                    abstract class B {
                        abstract public function stop(): never;
                        abstract public static function halt(): never;
                        abstract public function run(): void;
                    }
                    abstract class A {
                        abstract public function b(): B;
                    }
                    function aOrNull(): ?A {
                        return null;
                    }

                    function callsStop(?A $a): bool {
                        return !$a?->b()->stop();
                    }

                    function callsHalt(?A $a): bool {
                        return !$a?->b()::halt();
                    }

                    $ran = aOrNull()?->b()->run();',
                'assertions' => [
                    '$ran' => 'null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'parentMagicMethodCall' => [
                'code' => '<?php
                    /** @psalm-no-seal-methods */
                    class Model {
                        /**
                         * @return static
                         */
                        public function __call(string $method, array $args) {
                            /** @psalm-suppress UnsafeInstantiation */
                            return new static;
                        }
                    }

                    class BlahModel extends Model {
                        /**
                         * @param mixed $input
                         */
                        public function create($input): BlahModel
                        {
                            return parent::create([]);
                        }
                    }

                    $m = new BlahModel();
                    $n = $m->create([]);',
                'assertions' => [
                    '$n' => 'BlahModel',
                ],
            ],
            'methodLevelGenericsWillBeInherited' => [
                'code' => '<?php
                    interface I
                    {
                        /**
                         * @template TResult
                         * @param TResult $value
                         * @return TResult
                         */
                        public function method(mixed $value): mixed;
                    }
                    final class A implements I
                    {
                        public function method(mixed $value): mixed
                        {
                            return $value;
                        }
                    }
                    $_v = (new A)->method("a");
                    /** @psalm-check-type-exact $_v = "a" */',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'phpdocObjectTypeAndReferenceInParameter' => [
                'code' => '<?php
                    class Foo {
                        /**
                         * @param object $object
                         */
                        public function bar(&$object): void {}
                    }
                    $x = new Foo();
                    $x->bar($x);',
            ],
            'conditional' => [
                'code' => '<?php

                    class Old {
                        public function x(): void {}
                    }
                    class Child1 extends Old {}
                    class Child2 extends Old {}

                    /**
                     * @template IsClient of bool
                     */
                    class A {
                        /**
                         * @psalm-param (IsClient is true ? Child1 : Child2) $var
                         */
                        public function test(Old $var): void {
                            $var->x();
                        }
                    }',
            ],
            'parentCallOfStaticReturnKeepsCallingClass' => [
                'code' => '<?php
                    abstract class P {
                        public function copy(): static {
                            return clone $this;
                        }

                        final public function __construct() {}

                        public static function make(): static {
                            return new static();
                        }
                    }

                    class C extends P {
                        public ?string $extra = null;

                        public function copy(): static {
                            $new = parent::copy();
                            $new->extra = "a";

                            return $new;
                        }

                        public static function make(): static {
                            $new = parent::make();
                            $new->extra = "b";

                            return $new;
                        }
                    }',
            ],
            'parentCallOfStaticReturnInNonFinalSubclass' => [
                'code' => '<?php
                    interface I {}

                    abstract class P implements I {
                        public function copy(): static {
                            return clone $this;
                        }
                    }

                    class F extends P {
                        public int $n = 0;

                        public function copy(): static {
                            $new = parent::copy();
                            $new->n = 1;

                            return $new;
                        }
                    }',
            ],
            'pdoSqliteCreateFunctionTakesFlags' => [
                'code' => '<?php
                    function register(PDO $pdo): void {
                        $pdo->sqliteCreateFunction("double", static fn(int $i): int => $i * 2, 1, 2048);
                    }',
                'assertions' => [],
                'ignored_issues' => ['DeprecatedMethod'],
                'php_version' => '7.4',
            ],
            'overrideWithAnExtraVariadicKeepsTheTemplatesOfTheStaticMethodBound' => [
                'code' => '<?php
                    /** @template TValue */
                    interface Enumerable
                    {
                        /**
                         * @template TWrapValue
                         * @param iterable<array-key, TWrapValue>|TWrapValue $value
                         * @return static<TWrapValue>
                         */
                        public static function wrap($value);

                        /**
                         * @template TTimesValue
                         * @param callable(int): TTimesValue $callback
                         * @return static<TTimesValue>
                         */
                        public static function times(int $number, ?callable $callback = null);
                    }

                    trait EnumeratesValues
                    {
                        /**
                         * @template TWrapValue
                         * @param iterable<array-key, TWrapValue>|TWrapValue $value
                         * @return static<TWrapValue>
                         */
                        public static function wrap($value, ...$args)
                        {
                            return new static();
                        }

                        /**
                         * @template TTimesValue
                         * @param callable(int): TTimesValue $callback
                         * @return static<TTimesValue>
                         */
                        public static function times(int $number, ?callable $callback = null, ...$args)
                        {
                            return new static();
                        }
                    }

                    /**
                     * @template TValue
                     * @implements Enumerable<TValue>
                     */
                    final class Collection implements Enumerable
                    {
                        use EnumeratesValues;

                        public function __construct() {}
                    }

                    /** @param array<string, int>|object $x */
                    function f($x): void {
                        $c = Collection::wrap($x);
                        $t = Collection::times(3, static fn(int $i): string => (string) $i);
                    }

                    /** @var array<string, int>|object $y */
                    $c = Collection::wrap($y);',
                'assertions' => [
                    '$c===' => 'Collection<int|object>',
                ],
                'ignored_issues' => ['UnusedVariable', 'UnusedParam', 'MissingParamType'],
                'php_version' => '8.0',
            ],
            'overrideOfAStubMethodWithATemplateKeepsItsParameterType' => [
                'code' => <<<'PHP'
                    <?php
                    /** @psalm-immutable */
                    final class MyEnumReflection extends ReflectionEnum
                    {
                        #[\Override]
                        public function isSubclassOf(ReflectionClass|string $class): bool
                        {
                            return false;
                        }
                    }

                    /** @param class-string $name */
                    function f(MyEnumReflection $r, ReflectionEnum $core, string $name): bool
                    {
                        $core->isSubclassOf($name);

                        return $r->isSubclassOf($name);
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'overrideDocumentingSomeParamsBindsTheTemplatesOfTheOthers' => [
                'code' => <<<'PHP'
                    <?php
                    abstract class Base
                    {
                        /**
                         * @template T
                         * @param T $value
                         * @param string $label
                         * @return T
                         */
                        abstract public function keep($value, $label);
                    }

                    final class Partial extends Base
                    {
                        /**
                         * @param string $label
                         */
                        #[\Override]
                        public function keep($value, $label)
                        {
                            return $value;
                        }
                    }

                    function f(Partial $p): int
                    {
                        return $p->keep(3, "x");
                    }
                PHP,
            ],
            'overrideOfAMethodWithATemplateWithoutDocblock' => [
                'code' => <<<'PHP'
                    <?php
                    class Base
                    {
                        /**
                         * @template J as object
                         * @param class-string<J> $class
                         */
                        public function take(string $class): bool
                        {
                            return true;
                        }
                    }

                    final class Child extends Base
                    {
                        #[\Override]
                        public function take(string $class): bool
                        {
                            return false;
                        }
                    }

                    /** @param class-string<stdClass> $name */
                    function f(Child $c, string $name): bool
                    {
                        return $c->take($name);
                    }
                PHP,
            ],
            'staticCallOfAMethodNamedByALiteral' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public static function a(): int { return 0; }
                    }

                    $m = 'a';
                    $r = Foo::$m();
                PHP,
                'assertions' => ['$r===' => 'int'],
            ],
            'staticCallOfMethodsNamedByLiterals' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public static function a(): int { return 0; }
                        public static function b(): string { return ""; }
                    }

                    $m = random_int(0, 1) ? 'a' : 'b';
                    $r = Foo::$m();
                PHP,
                'assertions' => ['$r===' => 'int|string'],
            ],
            'staticCallOfMethodsNamedByLiteralsOneOfThemEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public static function a(): int { return 0; }
                        public static function __callStatic(string $name, array $args): string { return ""; }
                    }

                    $m = random_int(0, 1) ? 'a' : '';
                    $r = Foo::$m();
                PHP,
                'assertions' => ['$r' => 'int|mixed'],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'instanceCallOfAMethodNamedByALiteral' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public function a(): int { return 0; }
                    }

                    $m = 'a';
                    $r = (new Foo())->$m();
                PHP,
                'assertions' => ['$r===' => 'int'],
            ],
            'instanceCallOfMethodsNamedByLiterals' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public function a(): int { return 0; }
                        public function b(): string { return ""; }
                    }

                    $m = random_int(0, 1) ? 'a' : 'b';
                    $r = (new Foo())->$m();
                PHP,
                'assertions' => ['$r===' => 'int|string'],
            ],
            'instanceCallOfAMethodNamedByAnEmptyString' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public function a(): int { return 0; }
                        public static function b(): int { return 0; }
                        public function __call(string $name, array $args): int { return 0; }
                    }

                    function f(?Foo $foo, bool $known): void {
                        $m = '';
                        (new Foo())->$m();
                        $foo?->$m();
                        (new Foo())->$m(...);

                        $m = $known ? 'a' : '';
                        (new Foo())->$m();
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableOfStaticMethodsNamedByLiterals' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public static function a(): int { return 0; }
                        public static function b(): string { return ""; }
                    }

                    $m = random_int(0, 1) ? 'a' : 'b';
                    $f = Foo::$m(...);
                PHP,
                'assertions' => ['$f===' => 'Closure[impure]():int|Closure[impure]():string'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableOfInstanceMethodsNamedByLiterals' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public function a(): int { return 0; }
                        public function b(): string { return ""; }
                    }

                    $m = random_int(0, 1) ? 'a' : 'b';
                    $f = (new Foo())->$m(...);
                PHP,
                'assertions' => ['$f===' => 'Closure[impure]():int|Closure[impure]():string'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableOfInstanceMethodsNamedByLiteralsOneOfThemEmpty' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public function a(): int { return 0; }
                        public function __call(string $name, array $args): string { return ""; }
                    }

                    $m = random_int(0, 1) ? 'a' : '';
                    $f = (new Foo())->$m(...);

                    function callableOf(Foo $foo, string $name): Closure {
                        return $foo->$name(...);
                    }
                PHP,
                'assertions' => ['$f===' => 'Closure[impure]|Closure[impure]():int'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableOfAStaticMethodOfSeveralClasses' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public static function a(): int { return 0; }
                    }
                    final class B {
                        public static function a(): string { return ""; }
                    }

                    $f = (random_int(0, 1) ? Foo::class : B::class)::a(...);
                PHP,
                'assertions' => ['$f===' => 'Closure[impure]():int|Closure[impure]():string'],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'staticCallOfMethodsNamedByLiteralsAssertsWhatEachAsserts' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        /**
                         * @param mixed $v
                         * @psalm-assert-if-true string $v
                         */
                        public static function isString($v): bool { return is_string($v); }

                        /**
                         * @param mixed $v
                         * @psalm-assert-if-true string $v
                         */
                        public static function isText($v): bool { return is_string($v); }
                    }

                    /** @var mixed */
                    $v = $_GET['v'];
                    $m = random_int(0, 1) ? 'isString' : 'isText';
                    $r = '';
                    if (Foo::$m($v)) {
                        $r = $v;
                    }
                PHP,
                'assertions' => ['$r===' => 'string'],
            ],
            'instanceCallOfMethodsNamedByLiteralsAssertsWhatEachAsserts' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        /**
                         * @param mixed $v
                         * @psalm-assert-if-true string $v
                         */
                        public function isString($v): bool { return is_string($v); }

                        /**
                         * @param mixed $v
                         * @psalm-assert-if-true string $v
                         */
                        public function isText($v): bool { return is_string($v); }
                    }

                    /** @var mixed */
                    $v = $_GET['v'];
                    $m = random_int(0, 1) ? 'isString' : 'isText';
                    $r = '';
                    if ((new Foo())->$m($v)) {
                        $r = $v;
                    }
                PHP,
                'assertions' => ['$r===' => 'string'],
            ],
            'instanceCallOfMethodsNamedByLiteralsAssertsOnlyWhatEachAsserts' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        /**
                         * @param mixed $v
                         * @psalm-assert-if-true string $v
                         */
                        public function isString($v): bool { return is_string($v); }

                        /** @param mixed $v */
                        public function accepts($v): bool { return true; }
                    }

                    /** @var mixed */
                    $v = $_GET['v'];
                    $m = random_int(0, 1) ? 'isString' : 'accepts';
                    $r = null;
                    if ((new Foo())->$m($v)) {
                        $r = $v;
                    }
                PHP,
                'assertions' => ['$r===' => 'mixed|null'],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'callOnSeveralReceiversAssertsOnlyWhatEachAsserts' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        /**
                         * @param mixed $v
                         * @psalm-assert-if-true string $v
                         */
                        public function check($v): bool { return is_string($v); }
                    }
                    final class Bar {
                        /** @param mixed $v */
                        public function check($v): bool { return true; }
                    }

                    /** @var mixed */
                    $v = $_GET['v'];
                    $o = random_int(0, 1) ? new Foo() : new Bar();
                    $r = null;
                    if ($o->check($v)) {
                        $r = $v;
                    }
                PHP,
                'assertions' => ['$r===' => 'mixed|null'],
                'ignored_issues' => ['MixedAssignment'],
            ],
            'callOnANullableReceiverKeepsItsAssertions' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        /**
                         * @param mixed $v
                         * @psalm-assert-if-true string $v
                         */
                        public function check($v): bool { return is_string($v); }
                    }

                    /** @var mixed */
                    $v = $_GET['v'];
                    $o = random_int(0, 1) ? new Foo() : null;
                    $r = null;
                    if ($o->check($v)) {
                        $r = $v;
                    }
                PHP,
                'assertions' => ['$r===' => 'null|string'],
                'ignored_issues' => ['PossiblyNullReference'],
            ],
            'callOnAFalsableReceiverKeepsItsAssertions' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        /**
                         * @param mixed $v
                         * @psalm-assert-if-true string $v
                         */
                        public function check($v): bool { return is_string($v); }
                    }

                    /** @var mixed */
                    $v = $_GET['v'];
                    $o = random_int(0, 1) ? new Foo() : false;
                    $r = null;
                    if ($o->check($v)) {
                        $r = $v;
                    }
                PHP,
                'assertions' => ['$r===' => 'null|string'],
                'ignored_issues' => ['PossiblyFalseReference'],
            ],
            'instanceCallOfMethodsNamedByLiteralsOneOfThemUndefinedKeepsTheAssertionsOfTheOthers' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        /**
                         * @param mixed $v
                         * @psalm-assert-if-true string $v
                         */
                        public function check($v): bool { return is_string($v); }
                    }

                    /** @var mixed */
                    $v = $_GET['v'];
                    $m = random_int(0, 1) ? 'check' : 'nope';
                    $r = null;
                    if ((new Foo())->$m($v)) {
                        $r = $v;
                    }
                PHP,
                'assertions' => ['$r===' => 'null|string'],
                'ignored_issues' => ['PossiblyUndefinedMethod'],
            ],
            'callOfAMethodMissingOnAReceiverThatASubclassMayDefineIsMixed' => [
                'code' => <<<'PHP'
                    <?php
                    interface Shape {}
                    final class Text {
                        public function id(): string { return ""; }
                    }
                    final class Square implements Shape {
                        public function id(): int { return 0; }
                    }

                    /** @param Shape|Text $t */
                    function f(object $t): void {
                        $i = $t->id();
                        /** @psalm-check-type-exact $i = mixed */
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedMethod', 'MixedAssignment'],
            ],
            'callOfAMethodMissingOnAFinalReceiverHasTheTypeOfTheOthers' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function id(): string { return ""; }
                    }
                    final class Blank {}

                    function f(Text|Blank $t): void {
                        $i = $t->id();
                        /** @psalm-check-type-exact $i = string */
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedMethod'],
                'php_version' => '8.0',
            ],
            'callOfAMethodThatNeverReturnsMissingOnAFinalReceiverEndsTheFunction' => [
                'code' => <<<'PHP'
                    <?php
                    final class Failure {
                        public function fail(): never { exit; }
                    }
                    final class Blank {}

                    function f(Failure|Blank $t): never {
                        $t->fail();
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => ['PossiblyUndefinedMethod'],
                'php_version' => '8.1',
            ],
            'receiverIsNotFalseAfterACall' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function id(): string { return ""; }
                    }

                    function f(Text|false $t): void {
                        $t->id();
                        /** @psalm-check-type-exact $t = Text */
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => ['PossiblyFalseReference'],
                'php_version' => '8.0',
            ],
            'templateReceiverIsNotNullAfterACall' => [
                'code' => <<<'PHP'
                    <?php
                    interface Text {
                        public function id(): string;
                    }
                    function needsText(Text $text): void { echo $text->id(); }

                    /**
                     * @template T of Text
                     * @template U of Text|null
                     * @param T|null $t
                     * @param U $u
                     * @return list{T, U}
                     */
                    function f(?Text $t, ?Text $u): array {
                        $t->id();
                        needsText($t);
                        $u->id();
                        needsText($u);
                        return [$t, $u];
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => ['PossiblyNullReference'],
            ],
            'callOnAnItemOfATemplateArray' => [
                'code' => <<<'PHP'
                    <?php
                    interface Text {
                        public function id(): string;
                    }

                    /**
                     * @template T of array<string, Text>
                     * @template K of key-of<T>
                     * @param T $texts
                     * @param T[K] $text
                     * @return T[K]
                     */
                    function f(array $texts, Text $text): Text {
                        $text->id();
                        return $text;
                    }
                PHP,
            ],
            'magicGetterThatReturnsTheSameEachTimeIsMemoized' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function __construct(private ?int $size) {}
                        /** @psalm-mutation-free */
                        public function size(): ?int { return $this->size; }
                    }
                    /** @method ?int size() */
                    final class PureMagic {
                        /** @psalm-pure */
                        public function __call(string $name, array $args): ?int { return strlen($name) > 3 ? 1 : null; }
                    }

                    function f(PureMagic $t): int {
                        return $t->size() !== null ? $t->size() : 0;
                    }
                    function g(Text|PureMagic $t): int {
                        return $t->size() !== null ? $t->size() : 0;
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'receiverTypesOfTheDocblockAreNotCertainAfterACallOneOfThemDoesNotHave' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function id(): string { return ""; }
                    }
                    final class Blank {}

                    /** @param Text|Blank $t */
                    function f($t): void {
                        $t->id();
                        if (!$t instanceof Text && !$t instanceof Blank) {
                            throw new Exception();
                        }
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => [
                    'PossiblyUndefinedMethod',
                    'DocblockTypeContradiction',
                    'RedundantConditionGivenDocblockType',
                ],
            ],
            'getterOfEachReceiverThatReturnsTheSameEachTimeIsMemoized' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function __construct(private ?int $size) {}
                        /** @psalm-mutation-free */
                        public function size(): ?int { return $this->size; }
                    }
                    final class Image {
                        public function __construct(private ?int $size) {}
                        /** @psalm-mutation-free */
                        public function size(): ?int { return $this->size; }
                    }

                    function f(Text|Image $t): int {
                        return $t->size() !== null ? $t->size() : 0;
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceCallOfAMethodNamedForEachTypeOfATemplateBound' => [
                'code' => <<<'PHP'
                    <?php
                    final class Validator {
                        public function validate(): int { return 0; }
                    }
                    final class Runner {
                        public function run(): string { return ""; }
                    }

                    /**
                     * @template T of Validator|Runner
                     * @param T $o
                     */
                    function f(object $o): int|string {
                        $m = $o instanceof Validator ? 'validate' : 'run';
                        return $o->$m();
                    }
                PHP,
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'instanceCallOfAMethodNamedForEachReceiver' => [
                'code' => <<<'PHP'
                    <?php
                    final class Validator {
                        public function validate(): int { return 0; }
                    }
                    final class Runner {
                        public function run(): string { return ""; }
                    }

                    /** @param Validator|Runner $o */
                    function f(object $o): int|string {
                        $m = $o instanceof Validator ? 'validate' : 'run';
                        return $o->$m();
                    }

                    $r = f(new Runner());
                    $s = (random_int(0, 1) ? new Validator() : new Runner())->{random_int(0, 1) ? 'validate' : 'run'}();
                PHP,
                'assertions' => ['$s===' => 'int|string'],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'intlParseTakesAnUndefinedOrNullOffset' => [
                'code' => '<?php
                    $number = new NumberFormatter("en", NumberFormatter::DECIMAL);
                    $number->parse("1", NumberFormatter::TYPE_DOUBLE, $parse);
                    $number->parseCurrency("$1", $currency, $parseCurrency);

                    $date = new IntlDateFormatter("en");
                    $date->parse("1/1/26", $dateParse);
                    $date->localtime("1/1/26", $localtime);

                    $null = null;
                    $number->parse("1", NumberFormatter::TYPE_DOUBLE, $null);
                    $dateNull = null;
                    $date->parse("1/1/26", $dateNull);',
                'assertions' => [
                    '$parse===' => 'int',
                    '$parseCurrency===' => 'int',
                    '$dateParse===' => 'int',
                    '$localtime===' => 'int',
                    '$null===' => 'int',
                    '$dateNull===' => 'int',
                ],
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
            'aByReferenceArgumentOnlySomeTargetsFillIsPossiblyUndefinedAfterTheCall' => [
                'code' => '<?php
                    final class A {
                        /** @param-out int $out */
                        public function m(mixed &$out = null): void {
                            $out = 1;
                        }
                    }

                    final class B {
                        public function m(mixed $_out = null): void {}
                    }

                    /** @psalm-suppress UndefinedGlobalVariable */
                    (random_int(0, 1) ? new A() : new B())->m($out);
                    echo $out;',
                'error_message' => 'PossiblyUndefinedGlobalVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'anIssueOfOnlyOneTargetOfACallIsReported' => [
                'code' => '<?php
                    final class A {
                        public static function f(int $_i): void {}
                    }

                    final class B {
                        public static function f(?int $_i): void {}
                    }

                    (random_int(0, 1) ? A::class : B::class)::f(null);',
                'error_message' => 'NullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'aVariablePassedByReferenceToTwoTargetsIsLimitedToTheTypesOfBoth' => [
                'code' => '<?php
                    final class A {
                        public int $kept = 0;

                        public function m(int &$x): void {
                            $this->kept = &$x;
                        }
                    }

                    final class B {
                        public int|string $kept = 0;

                        public function m(int|string &$x): void {
                            $this->kept = &$x;
                        }
                    }

                    function aFirst(A|B $o): float {
                        $x = 1;
                        $o->m($x);
                        $x = 2.5;
                        return $x;
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:21:25 - Variable $x is limited to values of type int|string',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'aVariablePassedByReferenceToATargetThatNeverReturnsIsNotLimitedByIt' => [
                'code' => '<?php
                    final class A {
                        public int $kept = 0;

                        public function m(int &$x): void {
                            $this->kept = &$x;
                        }
                    }

                    final class B {
                        public int|string $kept = 0;

                        public function m(int|string &$x): never {
                            $this->kept = &$x;
                            exit;
                        }
                    }

                    function f(A|B $o): string {
                        $x = 1;
                        $o->m($x);
                        $x = "b";
                        return $x;
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:22:25 - Variable $x is limited to values of type int',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'aVariablePassedByReferenceToAStaticTargetThatNeverReturnsIsNotLimitedByIt' => [
                'code' => '<?php
                    final class A {
                        public static int $kept = 0;

                        public static function m(int &$x): void {
                            self::$kept = &$x;
                        }
                    }

                    final class B {
                        public static int|string $kept = 0;

                        public static function m(int|string &$x): never {
                            self::$kept = &$x;
                            exit;
                        }
                    }

                    /** @param class-string<A>|class-string<B> $c */
                    function f(string $c): string {
                        $x = 1;
                        $c::m($x);
                        $x = "b";
                        return $x;
                    }',
                'error_message' => 'ReferenceConstraintViolation - src' . DIRECTORY_SEPARATOR . 'somefile.php:23:25 - Variable $x is limited to values of type int',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nullCheckOfANullsafeResultAfterTheCheckOfItsReceiverIsRedundant' => [
                'code' => '<?php
                    final class Foo {
                        public function start(): string {
                            return "test";
                        }
                    }

                    function f(?Foo $foo): void {
                        $id = $foo?->start();

                        if ($foo !== null && $id !== null) {
                            echo $id;
                        }
                    }',
                'error_message' => 'RedundantCondition',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'ignoredNullInABranchDoesNotHideTheNullBeforeIt' => [
                'code' => '<?php
                    /** @psalm-ignore-nullable-return */
                    function maybeName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(bool $c): int {
                        $name = null;
                        if ($c) {
                            $name = maybeName();
                        }
                        return strlen($name);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'ignoredNullDoesNotHideTheNullOfABranchAfterIt' => [
                'code' => '<?php
                    /** @psalm-ignore-nullable-return */
                    function maybeName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(bool $c): int {
                        $name = maybeName();
                        if ($c) {
                            $name = null;
                        }
                        return strlen($name);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'ignoredNullDoesNotHideTheNullableReturnOfABranchAfterIt' => [
                'code' => '<?php
                    /** @psalm-ignore-nullable-return */
                    function maybeName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function realName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(bool $c): int {
                        $name = maybeName();
                        if ($c) {
                            $name = realName();
                        }
                        return strlen($name);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'ignoredNullDoesNotHideTheNullOfTheOtherBranchOfATernary' => [
                'code' => '<?php
                    /** @psalm-ignore-nullable-return */
                    function maybeName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(bool $c): int {
                        return strlen($c ? maybeName() : null);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'ignoredNullInALoopDoesNotHideTheNullBeforeIt' => [
                'code' => '<?php
                    /** @psalm-ignore-nullable-return */
                    function maybeName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(): int {
                        $name = null;
                        while (rand(0, 1)) {
                            $name = maybeName();
                        }
                        return strlen($name);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'ignoredNullBeforeALoopDoesNotHideTheNullOfAnIteration' => [
                'code' => '<?php
                    /** @psalm-ignore-nullable-return */
                    function maybeName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(): void {
                        $name = maybeName();
                        while (rand(0, 1)) {
                            echo strlen($name);
                            $name = null;
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'ignoredNullBeforeALoopDoesNotHideTheNullableReturnOfAnIteration' => [
                'code' => '<?php
                    /** @psalm-ignore-nullable-return */
                    function maybeName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function realName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(): void {
                        $name = maybeName();
                        while (rand(0, 1)) {
                            echo strlen($name);
                            $name = realName();
                        }
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'ignoredFalseInABranchDoesNotHideTheFalseBeforeIt' => [
                'code' => '<?php
                    /** @psalm-ignore-falsable-return */
                    function maybeName(): string|false {
                        return rand(0, 1) ? "a" : false;
                    }

                    function f(bool $c): int {
                        $name = false;
                        if ($c) {
                            $name = maybeName();
                        }
                        return strlen($name);
                    }',
                'error_message' => 'PossiblyFalseArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'ignoredFalseDoesNotHideTheFalseOfABranchAfterIt' => [
                'code' => '<?php
                    /** @psalm-ignore-falsable-return */
                    function maybeName(): string|false {
                        return rand(0, 1) ? "a" : false;
                    }

                    function f(bool $c): int {
                        $name = maybeName();
                        if ($c) {
                            $name = false;
                        }
                        return strlen($name);
                    }',
                'error_message' => 'PossiblyFalseArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'ignoredNullDoesNotHideTheNullableReturnReplacingACheckedValue' => [
                'code' => '<?php
                    /** @psalm-ignore-nullable-return */
                    function maybeName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function realName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(): int {
                        $name = maybeName();
                        if ($name === "a") {
                            $name = realName();
                        }
                        return strlen($name);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'ignoredFalseDoesNotHideTheFalsableReturnReplacingACheckedValue' => [
                'code' => '<?php
                    /** @psalm-ignore-falsable-return */
                    function maybeName(): string|false {
                        return rand(0, 1) ? "a" : false;
                    }

                    function realName(): string|false {
                        return rand(0, 1) ? "a" : false;
                    }

                    function f(): int {
                        $name = maybeName();
                        if ($name === "a") {
                            $name = realName();
                        }
                        return strlen($name);
                    }',
                'error_message' => 'PossiblyFalseArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'ignoredFalseDoesNotHideTheFalsableReturnOfABranchAfterIt' => [
                'code' => '<?php
                    /** @psalm-ignore-falsable-return */
                    function maybeName(): string|false {
                        return rand(0, 1) ? "a" : false;
                    }

                    function realName(): string|false {
                        return rand(0, 1) ? "a" : false;
                    }

                    function f(bool $c): int {
                        $name = maybeName();
                        if ($c) {
                            $name = realName();
                        }
                        return strlen($name);
                    }',
                'error_message' => 'PossiblyFalseArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'ignoredNullBeforeALoopDoesNotHideTheNullableReturnReadAfterIt' => [
                'code' => '<?php
                    /** @psalm-ignore-nullable-return */
                    function maybeName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function realName(): ?string {
                        return rand(0, 1) ? "a" : null;
                    }

                    function f(): int {
                        $name = maybeName();
                        while (rand(0, 1)) {
                            $name = realName();
                        }
                        return strlen($name);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'ignoredFalseBeforeALoopDoesNotHideTheFalsableReturnReadAfterIt' => [
                'code' => '<?php
                    /** @psalm-ignore-falsable-return */
                    function maybeName(): string|false {
                        return rand(0, 1) ? "a" : false;
                    }

                    function realName(): string|false {
                        return rand(0, 1) ? "a" : false;
                    }

                    function f(): int {
                        $name = maybeName();
                        while (rand(0, 1)) {
                            $name = realName();
                        }
                        return strlen($name);
                    }',
                'error_message' => 'PossiblyFalseArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'ignoredNullOfACallDoesNotHideTheShortCircuitOfItsNullsafeChain' => [
                'code' => '<?php
                    final class User {
                        public function self(): User {
                            return $this;
                        }

                        /** @psalm-ignore-nullable-return */
                        public function name(): ?string {
                            return rand(0, 1) ? "a" : null;
                        }
                    }

                    function f(?User $user): int {
                        return strlen($user?->self()->name());
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'ignoredNullOfAStaticCallDoesNotHideTheShortCircuitOfItsNullsafeChain' => [
                'code' => '<?php
                    final class User {
                        public function self(): User {
                            return $this;
                        }

                        /** @psalm-ignore-nullable-return */
                        public static function name(): ?string {
                            return rand(0, 1) ? "a" : null;
                        }
                    }

                    function f(?User $user): int {
                        return strlen($user?->self()::name());
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'ignoredNullOfAReceiverDoesNotHideTheNullOfItsProperty' => [
                'code' => '<?php
                    final class User {
                        public ?string $name = null;

                        /** @psalm-ignore-nullable-return */
                        public static function find(): ?User {
                            return rand(0, 1) ? new User() : null;
                        }
                    }

                    function f(): int {
                        return strlen(User::find()->name);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'realNullOfALinkAfterAnIgnoredNullInANullsafeChainIsReported' => [
                'code' => '<?php
                    final class User {
                        public string $name = "a";

                        /** @psalm-ignore-nullable-return */
                        public function next(): ?User {
                            return rand(0, 1) ? new User() : null;
                        }

                        public function real(): ?User {
                            return rand(0, 1) ? new User() : null;
                        }

                        /**
                         * @return ?array<string, string>
                         * @psalm-ignore-nullable-return
                         */
                        public function items() {
                            return rand(0, 1) ? ["a" => "b"] : null;
                        }

                        public function name(): string {
                            return "a";
                        }
                    }

                    function f(?User $user): ?string {
                        return $user?->next()->real()->name();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeResultThatIsNullableItselfMayBeNullWhereItsReceiverIsNot' => [
                'code' => '<?php
                    final class Foo {
                        public ?Foo $next = null;
                        public string $name = "n";

                        public function start(): string {
                            return "test";
                        }

                        public function maybe(): ?string {
                            return null;
                        }

                        public function cancel(string $id): void {
                            echo $id;
                        }
                    }

                    function f(?Foo $foo, ?Foo $other): void {
                        $id = $foo?->maybe();
                        $foo?->cancel($id);
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeResultMayBeNullWhereAReassignedReceiverIsNot' => [
                'code' => '<?php
                    final class Foo {
                        public ?Foo $next = null;
                        public string $name = "n";

                        public function start(): string {
                            return "test";
                        }

                        public function maybe(): ?string {
                            return null;
                        }

                        public function cancel(string $id): void {
                            echo $id;
                        }
                    }

                    function f(?Foo $foo, ?Foo $other): void {
                        $id = $foo?->start();
                        $foo = $other;
                        $foo?->cancel($id);
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'reassignedNullsafeResultIsNotTiedToItsReceiver' => [
                'code' => '<?php
                    final class Foo {
                        public ?Foo $next = null;
                        public string $name = "n";

                        public function start(): string {
                            return "test";
                        }

                        public function maybe(): ?string {
                            return null;
                        }

                        public function cancel(string $id): void {
                            echo $id;
                        }
                    }

                    function f(?Foo $foo, ?Foo $other): void {
                        $id = $foo?->start();
                        $id = $other?->start();
                        $foo?->cancel($id);
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'resultOfTwoNullsafeLinksMayBeNullWhereTheFirstReceiverIsNot' => [
                'code' => '<?php
                    final class Foo {
                        public ?Foo $next = null;
                        public string $name = "n";

                        public function start(): string {
                            return "test";
                        }

                        public function maybe(): ?string {
                            return null;
                        }

                        public function cancel(string $id): void {
                            echo $id;
                        }
                    }

                    function f(?Foo $foo, ?Foo $other): void {
                        $id = $foo?->next?->start();
                        $foo?->cancel($id);
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'resultOfTwoNullsafeLinksMayBeNullWhereAReassignedReceiverIsNot' => [
                'code' => '<?php
                    final class Foo {
                        public ?Foo $next = null;

                        public function start(): string {
                            return "test";
                        }

                        public function cancel(string $id): void {
                            echo $id;
                        }
                    }

                    function f(?Foo $foo, Foo $other): void {
                        $id = $foo?->next?->start();
                        if ($foo !== null) {
                            $foo->next = $other;
                        }
                        $foo?->next?->cancel($id);
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeResultIsNullWhereItsReceiverMayBe' => [
                'code' => '<?php
                    final class Foo {
                        public ?Foo $next = null;
                        public string $name = "n";

                        public function start(): string {
                            return "test";
                        }

                        public function maybe(): ?string {
                            return null;
                        }

                        public function cancel(string $id): void {
                            echo $id;
                        }
                    }

                    function f(?Foo $foo, ?Foo $other): void {
                        $id = $foo?->start();
                        echo strlen($id);
                    }',
                'error_message' => 'PossiblyNullArgument',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'isCallableOfAPublicMethodIsRedundant' => [
                'code' => '<?php
                    final class Task {
                        public function handle(): void {}
                    }

                    function dispatch(Task $task): void {
                        if (is_callable([$task, "handle"])) {
                            $task->handle();
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'methodExistsOfAPrivateMethodIsRedundant' => [
                'code' => '<?php
                    final class Job {
                        private function secret(): void {}
                        public function run(): void {
                            $this->secret();
                        }
                    }

                    function dispatch(Job $job): void {
                        if (method_exists($job, "secret")) {
                            $job->run();
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'methodExistsOfAnEnumWithoutTheMethodIsImpossible' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;
                    }

                    function f(Suit $s): void {
                        if (method_exists($s, "missing")) {
                            echo "never";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'methodExistsOfAnEnumWithTheMethodIsRedundant' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;

                        public function label(): string {
                            return "x";
                        }
                    }

                    function f(Suit $s): void {
                        if (method_exists($s, "label")) {
                            echo "always";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'isCallableOfAnEnumWithAPublicMethodIsRedundant' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;

                        public function label(): string {
                            return "x";
                        }
                    }

                    function f(Suit $s): void {
                        if (is_callable([$s, "label"])) {
                            echo "always";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'methodExistsOfAnEnumForAMethodEveryEnumHasIsRedundant' => [
                'code' => '<?php
                    enum Suit {
                        case Hearts;

                        public function label(): string {
                            return "x";
                        }
                    }

                    function f(Suit $s): void {
                        if (method_exists($s, "cases")) {
                            echo "always";
                        }
                    }',
                'error_message' => 'RedundantCondition - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:29',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'staticCallOfAnotherMethodThanTheCheckedOne' => [
                'code' => '<?php
                    class A {}

                    function f(A $a): void {
                        if (method_exists($a, "bar")) {
                            $a::baz();
                        }
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29',
            ],
            'staticCallOnAClassStringOfAnotherMethodThanTheCheckedOne' => [
                'code' => '<?php
                    class A {}

                    /** @param class-string<A> $a */
                    function f(string $a): void {
                        if (method_exists($a, "bar")) {
                            $a::baz();
                        }
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29',
            ],
            'staticCallWhereTheMethodDoesNotExist' => [
                'code' => '<?php
                    class A {}

                    function f(A $a): void {
                        if (!method_exists($a, "bar")) {
                            $a::bar();
                        }
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29',
            ],
            'staticCallAfterTheCheckOfTheMethod' => [
                'code' => '<?php
                    class A {}

                    /** @param class-string<A> $a */
                    function f(string $a): void {
                        if (method_exists($a, "bar")) {
                            $a::bar();
                        }
                        $a::bar();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25',
            ],
            'staticCallOfAMissingMethodOfAFinalClassAfterCheckingExistence' => [
                'code' => '<?php
                    final class A {}

                    function f(A $a): void {
                        if (method_exists($a, "bar")) {
                            $a::bar();
                        }
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:29',
            ],
            'staticCallOfAMissingMethodOfAnIntersectionWithAFinalClassAfterCheckingExistence' => [
                'code' => '<?php
                    interface I {}
                    final class A {}

                    /** @param I&A $a */
                    function f(I $a): void {
                        if (method_exists($a, "bar")) {
                            $a::bar();
                        }
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
            ],
            'instantiateAnImplementationAfterCheckingExistence' => [
                'code' => '<?php
                    interface I {}
                    class A implements I {}

                    /** @param class-string<I> $a */
                    function f(string $a): void {
                        if (method_exists($a, "bar") && is_a($a, A::class, true)) {
                            new $a();
                        }
                    }',
                'error_message' => 'UnsafeInstantiation - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:29',
            ],
            'narrowAClassStringToAFinalClassWithoutTheCheckedMethod' => [
                'code' => '<?php
                    class A {}
                    final class WithoutMethod extends A {}

                    /** @param class-string<A> $a */
                    function f(string $a): void {
                        if (method_exists($a, "bar") && is_a($a, WithoutMethod::class, true)) {
                            $a::bar();
                        }
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29',
            ],
            'argumentOfAStaticCallAfterCheckingExistenceIsAnalysed' => [
                'code' => '<?php
                    class A {}

                    function f(A $a): void {
                        if (method_exists($a, "bar")) {
                            $a::bar(missing());
                        }
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:37',
            ],
            'staticCallOnAnyObjectOfAnotherMethodThanTheCheckedOne' => [
                'code' => '<?php
                    function f(object $a): void {
                        if (method_exists($a, "bar")) {
                            $a::baz();
                        }
                    }',
                'error_message' => 'MixedMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
            ],
            'pdoStatementLobStreamContentsCanBeFalse' => [
                'code' => '<?php
                    function read(\PDOStatement $stmt): string {
                        $rows = $stmt->fetchAll(\PDO::FETCH_NUM);
                        $data = $rows[0][0] ?? "";
                        return is_resource($data) ? stream_get_contents($data) : (string) $data;
                    }',
                'error_message' => 'FalsableReturnStatement',
            ],
            'offsetGetAmongLiteralNamesInIssetOnANullableReceiverIsACallOnNull' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        /** @return array<string, int> */
                        public function offsetGet(string $k): array { return [$k => 1]; }

                        /** @return array<string, int> */
                        public function other(string $k): array { return [$k => 1]; }
                    }

                    function f(?Foo $o): bool {
                        $m = random_int(0, 1) ? 'offsetGet' : 'other';
                        return isset($o->$m('k')['x']);
                    }
                PHP,
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:26',
            ],
            'argumentAssigningANullableValueToTheReceiverLeavesItNullable' => [
                'code' => '<?php
                    final class Box {
                        public function foo(mixed $_x): self {
                            return $this;
                        }

                        public function get(): int {
                            return 1;
                        }
                    }

                    function maybe(): ?Box {
                        return rand(0, 1) ? new Box() : null;
                    }

                    function f(Box $h): void {
                        $h->foo($h = maybe());
                        $h->get();
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:29',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'argumentDestructuringANullableValueIntoTheReceiverLeavesItNullable' => [
                'code' => '<?php
                    final class Box {
                        public function foo(mixed $_x): self {
                            return $this;
                        }

                        public function get(): int {
                            return 1;
                        }
                    }

                    function maybe(): ?Box {
                        return rand(0, 1) ? new Box() : null;
                    }

                    function f(Box $h): void {
                        $h->foo([$h] = [maybe()]);
                        $h->get();
                    }',
                'error_message' => 'PossiblyNullReference - src' . DIRECTORY_SEPARATOR . 'somefile.php:18:29',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticOfCallOnAnotherObjectIsNotTheCallerStatic' => [
                'code' => '<?php
                    class Bag {
                        public function fluent(): static {
                            return $this;
                        }

                        public function copyOf(self $other): static {
                            return $other->fluent();
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticOfPureMethodIsTheTemplateBoundByAnInterfaceThatExtendsTheDeclaringOne' => [
                'code' => '<?php
                    interface Factory {
                        /** @psalm-pure */
                        public static function make(): static;
                    }
                    interface Widget extends Factory {}

                    /**
                     * @template T of Widget
                     * @param T $widget
                     */
                    function build(Widget $widget): void {
                        $made = $widget::make();
                        /** @psalm-trace $made */;
                    }',
                'error_message' => 'Trace - src' . DIRECTORY_SEPARATOR . 'somefile.php:14:50 - $made: T:fn-build as Widget',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'staticOfThisNotReboundByCallOnTemplatedResult' => [
                'code' => '<?php
                    /** @template T */
                    final class B {
                        /** @return T&B<T> */
                        public function some() {
                            throw new Exception();
                        }
                    }

                    interface I {}

                    class P {
                        /** @return B<static&I> */
                        public function bi() {
                            throw new Exception();
                        }

                        public function f(): int {
                            return $this->bi()->some();
                        }
                    }',
                'error_message' => 'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:36 - '
                    . 'The inferred type \'I&B<I&P&static>&P&static\' does not match',
            ],
            'psalmOverloadOfAConstructorRejectsAMixOfTheSignatures' => [
                'code' => '<?php
                    final class Version {
                        /**
                         * @psalm-overload (string $first)
                         * @psalm-overload (int $first, int $second)
                         */
                        public function __construct(string|int $first, ?int $second = null) {
                        }
                    }

                    new Version("a", "b");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:11:33 - '
                    . 'Argument 1 of Version::__construct expects int, but \'a\' provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadOfAnInheritedConstructorIsSelectedByTheArguments' => [
                'code' => '<?php
                    class Base {
                        /**
                         * @psalm-overload (string $first)
                         * @psalm-overload (int $first, int $second)
                         */
                        public function __construct(string|int $first, ?int $second = null) {
                        }
                    }

                    final class Child extends Base {}

                    new Child("a", "b");',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:31 - '
                    . 'Argument 1 of Child::__construct expects int, but \'a\' provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadOfAMethodReportsAMethodOfTheOtherResult' => [
                'code' => '<?php
                    final class PagedResult {
                        public function getPageCount(): int {
                            return 1;
                        }
                    }

                    final class PlainResult {
                        public function getAllRecords(): array {
                            return [];
                        }
                    }

                    final class Repository {
                        /**
                         * @psalm-overload (int $argument): PagedResult
                         * @psalm-overload (string $argument): PlainResult
                         */
                        public function search(int|string $argument): object {
                            return new PlainResult();
                        }
                    }

                    (new Repository())->search(1)->getAllRecords();',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:24:52 - '
                    . 'Method PagedResult::getAllRecords does not exist',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'psalmOverloadOfAStaticMethodWithoutAMatchingOneReportsTheLastDeclared' => [
                'code' => '<?php
                    final class Registry {
                        /**
                         * @psalm-overload (string $id): int
                         * @psalm-overload (int $id): string
                         */
                        public static function find(string|int $id): int|string {
                            return 0;
                        }
                    }

                    Registry::find(1.5);',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:36',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'undefinedMethodOnAnObjectShapeIntersectedWithAClassIsReported' => [
                'code' => '<?php
                    class Card {}

                    /** @param object{last4: string}&Card $card */
                    function f(object $card): void {
                        $card->missing();
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'mixedMethodCallOnAnObjectShapeNamesItsMethods' => [
                'code' => '<?php
                    /** @param object{exp_month: int} $card */
                    function f(object $card): void {
                        $card->offsetGet("a");
                    }',
                'error_message' => 'MixedMethodCall - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:32 - Cannot determine the methods of $card (object{exp_month:int})'
                    . ' when calling method offsetGet',
            ],
            'mixedMethodCallOnAnObjectNamesItsMethods' => [
                'code' => '<?php
                    function f(object $o): void {
                        $o->foo();
                    }',
                'error_message' => 'MixedMethodCall - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:3:29 - Cannot determine the methods of $o (object) when calling method foo',
            ],
            'mixedMethodCallOnAMixedValueStillNamesItsType' => [
                'code' => '<?php
                    /** @param mixed $m */
                    function f($m): void {
                        $m->foo();
                    }',
                'error_message' => 'MixedMethodCall - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:4:29 - Cannot determine the type of $m when calling method foo',
            ],
            'argumentOfAShortCircuitedCallWithAnotherNullableVariable' => [
                'code' => '<?php
                    final class Entry {
                        public DateTime $date;
                        public string $format = "Y";

                        public function __construct() {
                            $this->date = new DateTime();
                        }

                        public function self(): self {
                            return $this;
                        }
                    }

                    function age(?Entry $entry, ?Entry $other): ?DateInterval {
                        return $entry?->date->diff($other->date);
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'variableAssignedInAnOffsetANullsafeOperatorShortCircuits' => [
                'code' => '<?php
                    final class Row {
                        public string $key = "k";
                        /** @var array<string, Row> */
                        public array $rows = [];
                    }

                    function f(?Row $row): void {
                        $row?->rows[$key = "a"];
                        echo $key;
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullItemAfterANullsafeOperatorThatShortCircuitsItsOffset' => [
                'code' => '<?php
                    final class Row {
                        public string $key = "k";
                        /** @var array<string, ?Row> */
                        public array $gaps = [];
                    }

                    function f(?Row $row): ?string {
                        return $row?->gaps[$row->key]->key;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:9:32 - Cannot get property on possibly null variable $row?->gaps[$row->key] of type Row|null',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'memoizedGetterForgottenInANestedBranchIsNotNarrowedAfterIt' => [
                'code' => '<?php
                    final class A {
                        private ?string $s = null;

                        /** @psalm-mutation-free */
                        public function get(): ?string {
                            return $this->s;
                        }

                        public function set(?string $s): void {
                            $this->s = $s;
                        }
                    }

                    function f(A $a, bool $b): string {
                        if ($a->get() !== null) {
                            if ($b) {
                                $a->set(null);
                            }

                            return $a->get();
                        }

                        return "";
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'splObjectStorageAttachChecksValueType' => [
                'code' => '<?php
                    /** @param SplObjectStorage<object, list<string>> $s */
                    function f(SplObjectStorage $s, object $o): void {
                        $s->attach($o, 5);
                    }',
                'error_message' => 'InvalidArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:40 - Argument 2 of SplObjectStorage::attach expects list<string>|null, but 5 provided',
            ],
            'splObjectStorageAttachChecksArrayValue' => [
                'code' => '<?php
                    /** @param SplObjectStorage<object, list<string>> $s */
                    function f(SplObjectStorage $s, object $o, array $g): void {
                        $s->attach($o, $g);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:40 - Argument 2 of SplObjectStorage::attach expects list<string>|null, but parent type array<array-key, mixed> provided',
            ],
            'splObjectStorageOverrideRenamingInfoParam' => [
                'code' => '<?php
                    /**
                     * @extends SplObjectStorage<object, string>
                     * @psalm-capabilities read-props|write-this-props
                     */
                    final class Storage extends SplObjectStorage {
                        /**
                         * @param string $data
                         * @psalm-capabilities read-props|write-this-props
                         */
                        public function setInfo($data): void {
                            parent::setInfo($data);
                        }
                    }',
                'error_message' => 'ParamNameMismatch',
            ],
            'methodAssertionOnMethodCallingTheAssertingMethodNotMemoized' => [
                'code' => '<?php
                    final class Foo { public function bar(): void {} }

                    final class Box {
                        private ?Foo $foo = null;

                        /** @psalm-assert-if-true Foo $this->get() */
                        public function has(): bool { return $this->foo !== null; }

                        public function get(): ?Foo { return $this->has() ? $this->foo : null; }
                    }

                    $box = new Box();
                    if ($box->has()) {
                        $box->get()->bar();
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'nullsafeMethodCallLooselyNotEqualToNullElseBranchKeepsPossiblyNullReceiver' => [
                'code' => '<?php
                    final class B {
                        public function test(): bool {
                            return false;
                        }

                        public function exec(): void {}
                    }

                    function f(?B $b): void {
                        if ($b?->test() != null) {
                            return;
                        }

                        $b->exec();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyLooselyEqualToNullKeepsPossiblyNullReceiver' => [
                'code' => '<?php
                    final class P {
                        public int $v = 0;

                        public function exec(): void {}
                    }

                    function f(?P $p): void {
                        if ($p?->v == null) {
                            $p->exec();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeNullableMethodCallNotIdenticalToNullElseBranchKeepsPossiblyNullReceiver' => [
                'code' => '<?php
                    final class B {
                        public function maybe(): ?bool {
                            return null;
                        }

                        public function exec(): void {}
                    }

                    function a(?B $b): void {
                        if ($b?->maybe() !== null) {
                            return;
                        }

                        $b->exec();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeMixedMethodCallNotIdenticalToNullElseBranchKeepsPossiblyNullReceiver' => [
                'code' => '<?php
                    final class B {
                        public function m(): mixed {
                            return null;
                        }

                        public function exec(): void {}
                    }

                    function a(?B $b): void {
                        if ($b?->m() !== null) {
                            return;
                        }

                        $b->exec();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeUntypedMethodCallNotIdenticalToNullElseBranchKeepsPossiblyNullReceiver' => [
                'code' => '<?php
                    final class B {
                        /** @psalm-suppress MissingReturnType */
                        public function u() {
                            return null;
                        }

                        public function exec(): void {}
                    }

                    function a(?B $b): void {
                        if ($b?->u() !== null) {
                            return;
                        }

                        $b->exec();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeTemplateMethodCallNotIdenticalToNullElseBranchKeepsPossiblyNullReceiver' => [
                'code' => '<?php
                    final class B {
                        /**
                         * @template T
                         * @param T $t
                         * @return T
                         */
                        public function id($t) {
                            return $t;
                        }

                        public function exec(): void {}
                    }

                    /**
                     * @template T
                     * @param T $x
                     */
                    function a(?B $b, $x): void {
                        if ($b?->id($x) !== null) {
                            return;
                        }

                        $b->exec();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeMixedPropertyFetchNotIdenticalToNullElseBranchKeepsPossiblyNullReceiver' => [
                'code' => '<?php
                    final class B {
                        public mixed $m = null;

                        public function exec(): void {}
                    }

                    function a(?B $b): void {
                        if ($b?->m !== null) {
                            return;
                        }

                        $b->exec();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeMethodCallNotIdenticalToNullElseBranchIsNullReceiver' => [
                'code' => '<?php
                    final class B {
                        public function test(): bool {
                            return true;
                        }

                        public function exec(): void {}
                    }

                    function a(?B $b): void {
                        if ($b?->test() !== null) {
                            return;
                        }

                        $b->exec();
                    }',
                'error_message' => 'NullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeMethodCallIdenticalToNullIsNullReceiver' => [
                'code' => '<?php
                    final class B {
                        public function test(): int {
                            return 1;
                        }

                        public function exec(): void {}
                    }

                    function a(?B $b): void {
                        if ($b?->test() === null) {
                            $b->exec();
                        }
                    }',
                'error_message' => 'NullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCheckThatFailsInAnArmOfMatchTrueKeepsPossiblyNullReceiver' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;

                        public function i(): int {
                            return 1;
                        }

                        public function j(int $j): int {
                            return $j;
                        }
                    }

                    function a(?A $a): int {
                        return match (true) {
                            $a?->i() !== 3 => $a->i,
                            default => 0,
                        };
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCheckInAnArmOfMatchFalseKeepsPossiblyNullReceiver' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;

                        public function i(): int {
                            return 1;
                        }

                        public function j(int $j): int {
                            return $j;
                        }
                    }

                    function a(?A $a): int {
                        return match (false) {
                            $a?->i() === 3 => $a->i,
                            default => 0,
                        };
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCheckInAnArmOfMatchTrueKeepsPossiblyNullReceiverInTheDefaultArm' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;

                        public function i(): int {
                            return 1;
                        }

                        public function j(int $j): int {
                            return $j;
                        }
                    }

                    function a(?A $a): int {
                        return match (true) {
                            $a?->i() === 3 => 1,
                            default => $a->i,
                        };
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCheckInAnArmOfMatchTrueWithAnArgumentReassigningTheReceiverDoesNotNarrowIt' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;

                        public function i(): int {
                            return 1;
                        }

                        public function j(int $j): int {
                            return $j;
                        }
                    }

                    function clear(?A &$a): int {
                        $a = null;

                        return 3;
                    }

                    function a(?A $a): int {
                        return match (true) {
                            $a?->j(clear($a)) === 3 => $a->i,
                            default => 0,
                        };
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCheckComparedToFalseKeepsPossiblyNullReceiver' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;

                        public function i(): int {
                            return 1;
                        }

                        public function j(int $j): int {
                            return $j;
                        }
                    }

                    function a(?A $a): int {
                        if (($a?->i() === 3) === false) {
                            return $a->i;
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCheckThatFailsComparedToTrueKeepsPossiblyNullReceiver' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;

                        public function i(): int {
                            return 1;
                        }

                        public function j(int $j): int {
                            return $j;
                        }
                    }

                    function a(?A $a): int {
                        if (($a?->i() !== 3) === true) {
                            return $a->i;
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCheckComparedToTrueKeepsPossiblyNullReceiverAfterTheIf' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;

                        public function i(): int {
                            return 1;
                        }

                        public function j(int $j): int {
                            return $j;
                        }
                    }

                    function a(?A $a): int {
                        if (($a?->i() === 3) === true) {
                            return 0;
                        }

                        return $a->i;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCheckComparedToTrueWithAnArgumentReassigningTheReceiverDoesNotNarrowIt' => [
                'code' => '<?php
                    final class A {
                        public int $i = 1;

                        public function i(): int {
                            return 1;
                        }

                        public function j(int $j): int {
                            return $j;
                        }
                    }

                    function clear(?A &$a): int {
                        $a = null;

                        return 3;
                    }

                    function a(?A $a): int {
                        if (($a?->j(clear($a)) === 3) === true) {
                            return $a->i;
                        }

                        return 0;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainWithTwoHopsNotIdenticalToNullDoesNotNarrowTheElseBranch' => [
                'code' => '<?php
                    final class Box {
                        public function get(): self { return $this; }
                    }

                    final class Holder {
                        public ?Box $box = null;
                    }

                    function f(?Holder $h): void {
                        if ($h?->box?->get() !== null) {
                            return;
                        }

                        echo $h->box === null ? "none" : "box";
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainWithTwoHopsAndAnArgumentReassigningTheReceiverDoesNotNarrowIt' => [
                'code' => '<?php
                    final class Box {
                        public function get(mixed $_x): self { return $this; }
                    }

                    final class Holder {
                        public ?Box $box = null;
                    }

                    function f(?Holder $h): void {
                        if ($h?->box?->get($h = null) !== null) {
                            echo $h->box === null ? "none" : "box";
                        }
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCallWithAnArgumentAssigningTheOffsetOfTheReceiverDoesNotNarrowIt' => [
                'code' => '<?php
                    final class Box {
                        public function ok(int $_i): bool { return (bool) rand(0, 1); }
                    }

                    /** @param array<int, Box|null> $boxes */
                    function f(array $boxes, int $i): void {
                        if (isset($boxes[$i], $boxes[$i + 1])) {
                            return;
                        }
                        if ($boxes[$i]?->ok($i++)) {
                            $boxes[$i]->ok(1);
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['PossiblyUndefinedIntArrayOffset'],
                'php_version' => '8.0',
            ],
            'nullsafeCallComparedToAConstantOfACallWritingTheReceiverDoesNotNarrowIt' => [
                'code' => '<?php
                    final class Box {
                        public const OFF = false;
                        public function isOn(): bool { return (bool) rand(0, 1); }
                    }

                    /** @return Box::class */
                    function clear(?Box &$box): string {
                        $box = rand(0, 1) ? new Box() : null;

                        return Box::class;
                    }

                    function f(?Box $box): void {
                        if ($box?->isOn() === clear($box)::OFF) {
                            $box->isOn();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCallThatIsNeverTheBoolConstantItIsComparedTo' => [
                'code' => '<?php
                    final class Box {
                        public const ON = true;
                        public function count(): int { return 1; }
                    }

                    function f(?Box $box): void {
                        if ($box?->count() === Box::ON) {
                            echo "never";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeCallThatIsNeverTheBoolLiteralItIsComparedTo' => [
                'code' => '<?php
                    final class Box {
                        public function count(): int { return 1; }
                    }

                    function f(?Box $box): void {
                        if ($box?->count() === true) {
                            echo "never";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'truthyNullsafeChainWithAnArgumentReassigningTheReceiverDoesNotNarrowIt' => [
                'code' => '<?php
                    final class Box {
                        public function get(): self { return $this; }
                        public function ok(?self $_box): bool { return (bool) rand(0, 1); }
                    }

                    function f(?Box $box, ?Box $other): void {
                        if ($box?->get()->ok($box = $other)) {
                            $box->get();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainWithTwoHopsAndAnInnerArgumentWritingTheRootByReferenceDoesNotNarrowIt' => [
                'code' => '<?php
                    final class Box {
                        public function get(): self { return $this; }
                        public function foo(mixed $_x): self { return $this; }
                    }

                    function setNull(?Box &$x): int {
                        $x = null;
                        return 1;
                    }

                    function f(?Box $h): void {
                        if ($h?->foo(setNull($h))?->get() !== null) {
                            $h->get();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainWithSeveralLinksNotIdenticalToNullDoesNotNarrowElseBranch' => [
                'code' => '<?php
                    final class P {
                        public int $v = 0;
                        public ?P $next = null;
                    }

                    function a(?P $p): void {
                        if ($p?->next?->v !== null) {
                            return;
                        }

                        echo $p->v;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafePropertyComparedToNullDoesNotNarrowTheOtherBranch' => [
                'code' => '<?php
                    final class B {
                        public ?string $value = null;
                    }
                    final class A {
                        public ?B $b = null;
                    }
                    function takesString(string $value): void {}
                    function f(A $a): void {
                        if ($a->b?->value !== null) {
                            return;
                        }
                        takesString($a->b?->value);
                    }',
                'error_message' => 'NullArgument - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:37',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unsafeInstantiationFromThis' => [
                'code' => '<?php
                    class A {
                        public function __construct(public int $i = 0) {}

                        public function copy(): static {
                            return new $this();
                        }
                    }',
                'error_message' => 'Cannot safely instantiate class A with "new $object" as its constructor',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unsafeInstantiationFromObjectWithArgumentsThatDontFitTheInterface' => [
                'code' => '<?php
                    interface Buildable {
                        public function __construct(int $i);
                    }

                    class Impl implements Buildable {
                        public function __construct(public int $i) {}
                    }

                    function f(Impl $o): Impl {
                        return new $o("x");
                    }',
                'error_message' => 'UnsafeInstantiation',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'unsafeInstantiationFromObject' => [
                'code' => '<?php
                    class A {}

                    class Alpha extends A {
                        public function __construct(string $a) {}
                    }

                    function foo(A $instance): A {
                        return new $instance();
                    }

                    foo(new Alpha("xxx"));',
                'error_message' => 'UnsafeInstantiation',
            ],
            'variableUnsetInABranchIsNotRestoredAfterIt' => [
                'code' => '<?php
                    function unsetThenReturn(?int $x): ?string {
                        if ($x !== null) {
                            unset($x);
                        }

                        return $x ?? null;
                    }',
                'error_message' => 'TypeDoesNotContainType',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'undefinedMethodOnATemplateBoundedByAnotherTemplate' => [
                'code' => '<?php
                    interface Document {
                        public function total(): int;
                    }

                    /**
                     * @template TDocument of Document
                     * @template TDraft of TDocument
                     * @param TDraft $draft
                     * @return mixed
                     */
                    function draftNope($draft) {
                        return $draft->nope();
                    }',
                'error_message' => 'PossiblyUndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:40 - Method Document::nope does not exist',
            ],
            'undefinedMethodOnAnUnboundedTemplateIntersectedWithAnInterface' => [
                'code' => '<?php
                    interface Sheet {
                        public function total(): int;
                    }

                    /**
                     * @template T
                     * @param T&Sheet $sheet
                     */
                    function total($sheet): void {
                        $sheet->missing();
                    }',
                'error_message' => 'PossiblyUndefinedMethod',
            ],
            'undefinedMethodOfAConditionalBoundOfAnIntersectedTemplate' => [
                'code' => '<?php
                    interface Sheet {}
                    interface Other {}

                    interface A {
                        public function total(): int;
                    }

                    /**
                     * @template M
                     * @template T of (M is string ? Other : A)|A
                     * @param T&Sheet $sheet
                     * @param M $m
                     */
                    function f($sheet, $m): void {
                        $sheet->total();
                    }',
                'error_message' => 'PossiblyUndefinedMethod',
            ],
            'undefinedStaticPropertyGivenToAMethodOfAnUnknownClass' => [
                'code' => '<?php
                    class Holder {}

                    /** @param mixed $query */
                    function run($query): void {
                        $query->where("name", Holder::$missing);
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => ['MixedMethodCall'],
            ],
            'undefinedStaticPropertyGivenToAnUnknownFunction' => [
                'code' => '<?php
                    class Holder {}

                    function run(): void {
                        unknown_function(Holder::$missing);
                    }',
                'error_message' => 'UndefinedPropertyFetch',
                'error_levels' => ['UndefinedFunction'],
            ],
            'staticCallOfInaccessibleMethodWithoutCallStatic' => [
                'code' => <<<'PHP'
                    <?php
                    final class Repository
                    {
                        protected function find(int $id): int
                        {
                            return $id;
                        }
                    }

                    Repository::find(1);
                    PHP,
                'error_message' => 'InvalidStaticInvocation',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'negatedMethodExistsOfAnObjectWithTheMethod' => [
                'code' => '<?php
                    class A {
                        public function bar(): void {}
                    }

                    function f(A $a): void {
                        if (!method_exists($a, "bar")) {
                            echo "no bar";
                        }
                    }',
                'error_message' => 'TypeDoesNotContainType',
            ],
            'methodExistsOfAVariableNameDoesNotGuardAnotherMethodInItsBody' => [
                'code' => '<?php
                    class A {}

                    function run(A $a, string $method): void {
                        if (method_exists($a, $method)) {
                            $a->unknown();
                        }
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33 - Method A::unknown does not exist',
            ],
            'methodExistsOfAVariableNameDoesNotGuardTheCodeAfterTheIf' => [
                'code' => '<?php
                    class A {}

                    function run(A $a, string $method): void {
                        if (method_exists($a, $method)) {
                            $a->$method();
                        }

                        $a->unknown();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Method A::unknown does not exist',
            ],
            'methodExistsOfAVariableNameDoesNotGuardTheCodeAfterAnEarlyReturn' => [
                'code' => '<?php
                    class A {}

                    function run(A $a, string $method): void {
                        if (!method_exists($a, $method)) {
                            return;
                        }

                        $a->unknown();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Method A::unknown does not exist',
            ],
            'methodExistsOfACallDoesNotGuardTheMethodAfterTheIf' => [
                'code' => '<?php
                    class A {
                        public function getA(): A {
                            return $this;
                        }
                    }

                    function run(A $a): void {
                        if (method_exists($a->getA(), "guarded")) {
                            $a->getA()->guarded();
                        }

                        $a->getA()->guarded();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:37 - Method A::guarded does not exist',
            ],
            'isCallableDoesNotGuardAnotherMethodInItsBody' => [
                'code' => '<?php
                    class A {}

                    function run(A $a, string $value): void {
                        if (is_callable($value)) {
                            $a->unknown();
                        }
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:33 - Method A::unknown does not exist',
            ],
            'isCallableDoesNotGuardAnotherMethodAfterTheIf' => [
                'code' => '<?php
                    class A {}

                    function run(A $a, string $value): void {
                        if (is_callable($value)) {
                            $value();
                        }

                        $a->unknown();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Method A::unknown does not exist',
            ],
            'isCallableDoesNotGuardAnotherMethodAfterAnEarlyReturn' => [
                'code' => '<?php
                    class A {}

                    function run(A $a, string $value): void {
                        if (!is_callable($value)) {
                            return;
                        }

                        $a->unknown();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:29 - Method A::unknown does not exist',
            ],
            'isCallableDoesNotGuardAStaticMethodAfterTheIf' => [
                'code' => '<?php
                    class A {}

                    function run(): void {
                        if (is_callable("A::guarded")) {
                            A::guarded();
                        }

                        A::guarded();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25 - Method A::guarded does not exist',
            ],
            'methodExistsOfAFalsyScalarIsImpossible' => [
                'code' => '<?php
                    /** @param scalar $x */
                    function f($x): void {
                        if (!$x && method_exists($x, "boot")) {}
                    }',
                'error_message' => 'DocblockTypeContradiction - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:29',
                'error_levels' => ['InvalidArgument'],
            ],
            'staticCallOnAnotherInstanceIsNotTheCallersStatic' => [
                'code' => '<?php
                    /** @psalm-consistent-constructor */
                    class Bag {
                        public static function create(): static {
                            return new static();
                        }

                        public function make(self $other): static {
                            return $other::create();
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'methodMissingFromALaterTypeOfAUnionTemplateBound' => [
                'code' => '<?php
                    final class Invoice {
                        public function total(): int { return 1; }
                    }

                    final class CreditNote {
                        public function total(): int { return -1; }
                        public function reason(): string { return ""; }
                    }

                    /**
                     * @template T of CreditNote|Invoice
                     * @param T $document
                     * @return mixed
                     */
                    function reason($document) {
                        return $document->reason();
                    }',
                'error_message' => 'PossiblyUndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:17:43 - Method Invoice::reason does not exist',
            ],
            'methodMissingFromATypeOfTheBoundOfATemplateNextToAnInterface' => [
                'code' => '<?php
                    interface Sheet {}

                    final class Invoice implements Sheet {
                        public function total(): int { return 1; }
                    }

                    final class CreditNote implements Sheet {
                        public function total(): int { return -1; }
                        public function reason(): string { return ""; }
                    }

                    /**
                     * @template T of CreditNote|Invoice
                     * @param Sheet&T $document
                     * @return mixed
                     */
                    function reason($document) {
                        return $document->reason();
                    }',
                'error_message' => 'PossiblyUndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:19:43',
            ],
            'mysqliBindResultRequiresOutputVariable' => [
                'code' => '<?php
                    function bind(mysqli_stmt $statement): void {
                        $statement->bind_result();
                    }',
                'error_message' => 'TooFewArguments',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'domDocumentLoadXmlTakesNonEmptyString' => [
                'code' => '<?php
                    function f(string $body): bool {
                        return (new DOMDocument())->loadXML($body);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:61 - Argument 1 of DOMDocument::loadXML expects non-empty-string, but parent type string provided',
            ],
            'domDocumentLoadHtmlTakesNonEmptyString' => [
                'code' => '<?php
                    function f(string $body): bool {
                        return (new DOMDocument())->loadHTML($body);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:62 - Argument 1 of DOMDocument::loadHTML expects non-empty-string, but parent type string provided',
            ],
            'mysqliExecuteQueryTakesNonEmptyString' => [
                'code' => '<?php
                    function f(mysqli $db, string $query): void {
                        $db->execute_query($query);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:44 - Argument 1 of mysqli::execute_query expects non-empty-string, but parent type string provided',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'mysqliExecuteQueryTakesListParams' => [
                'code' => '<?php
                    function f(mysqli $db, array $params): void {
                        $db->execute_query("SELECT ?", $params);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:56 - Argument 2 of mysqli::execute_query expects list<mixed>|null, but parent type array<array-key, mixed> provided',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'mysqliExecuteQueryFunctionTakesNonEmptyString' => [
                'code' => '<?php
                    function f(mysqli $db, string $query): void {
                        mysqli_execute_query($db, $query);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:51 - Argument 2 of mysqli_execute_query expects non-empty-string, but parent type string provided',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'mysqliExecuteQueryFunctionTakesListParams' => [
                'code' => '<?php
                    function f(mysqli $db, array $params): void {
                        mysqli_execute_query($db, "SELECT ?", $params);
                    }',
                'error_message' => 'ArgumentTypeCoercion - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:63 - Argument 3 of mysqli_execute_query expects list<mixed>|null, but parent type array<array-key, mixed> provided',
                'error_levels' => [],
                'php_version' => '8.2',
            ],
            'dateTimeInterfaceMicrosecondBeforeEightFour' => [
                'code' => '<?php
                    function microseconds(DateTimeInterface $date): void {
                        $date->getMicrosecond();
                    }',
                // The runtime determines whether this is an absent interface method or a version-gated method.
                'error_message' => 'src' . DIRECTORY_SEPARATOR . 'somefile.php:3:32 - Method DateTimeInterface::getMicrosecond',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'staticInvocation' => [
                'code' => '<?php
                    class Foo {
                        public function barBar(): void {}
                    }

                    Foo::barBar();',
                'error_message' => 'InvalidStaticInvocation',
            ],
            'parentStaticCall' => [
                'code' => '<?php
                    class A {
                        /** @return void */
                        public function foo(){}
                    }

                    class B extends A {
                        /** @return void */
                        public static function bar(){
                            parent::foo();
                        }
                    }',
                'error_message' => 'InvalidStaticInvocation',
            ],
            'mixedMethodCall' => [
                'code' => '<?php
                    class Foo {
                        public static function barBar(): void {}
                    }

                    /** @var mixed */
                    $a = (new Foo());

                    $a->barBar();',
                'error_message' => 'MixedMethodCall',
            ],
            'invalidMethodCall' => [
                'code' => '<?php
                    ("hello")->someMethod();',
                'error_message' => 'InvalidMethodCall',
            ],
            'methodCallOnCallable' => [
                'code' => '<?php
                    /** @param callable $handler a closure when $bind is true */
                    function bind($handler, bool $bind): void {
                        if ($bind) {
                            $handler->bindTo(null);
                        }
                    }',
                'error_message' => 'PossiblyInvalidMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:39 - Cannot call method on possible callable[impure] variable $handler',
            ],
            'invokeCallOnCallable' => [
                'code' => '<?php
                    function f(callable $handler): void {
                        $handler->__invoke();
                    }',
                'error_message' => 'PossiblyInvalidMethodCall - src' . DIRECTORY_SEPARATOR . 'somefile.php:3:35 - Cannot call method on possible callable[impure] variable $handler',
            ],
            'invokeCallOnCallableWithAnArgumentItDoesNotAccept' => [
                'code' => '<?php
                    /** @param callable(int): string $handler */
                    function f($handler): void {
                        $handler->__invoke("a");
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => ['PossiblyInvalidMethodCall'],
            ],
            'argumentsOfAMethodCallOnCallableAreAnalyzed' => [
                'code' => '<?php
                    function f(callable $handler): void {
                        $handler->bindTo($undefined);
                    }',
                'error_message' => 'PossiblyUndefinedVariable',
                'error_levels' => ['PossiblyInvalidMethodCall'],
            ],
            'possiblyInvalidMethodCall' => [
                'code' => '<?php
                    class A1 {
                        public function methodOfA(): void {
                        }
                    }

                    /** @param A1|string $x */
                    function example($x, bool $isObject) : void {
                        if ($isObject) {
                            $x->methodOfA();
                        }
                    }',
                'error_message' => 'PossiblyInvalidMethodCall',
            ],
            'staticNonStaticInvocationFromAStaticMethod' => [
                'code' => '<?php
                    abstract class Base {
                        public function fooFoo(): void {}

                        public static function barBar(): void {
                            static::fooFoo();
                        }
                    }

                    final class Child extends Base {
                        #[\Override]
                        public function fooFoo(): void {}
                    }',
                'error_message' => 'NonStaticSelfCall',
                'error_levels' => [],
                'php_version' => '8.3',
            ],
            'selfNonStaticInvocation' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(): void {}

                        public static function barBar(): void {
                            self::fooFoo();
                        }
                    }',
                'error_message' => 'NonStaticSelfCall',
            ],
            'noParent' => [
                'code' => '<?php
                    class Foo {
                        public function barBar(): void {
                            parent::barBar();
                        }
                    }',
                'error_message' => 'ParentNotFound',
            ],
            'noParentWhateverTheCaseOfTheKeyword' => [
                'code' => '<?php
                    class Foo {
                        public function barBar(): void {
                            Parent::barBar();
                        }
                    }',
                'error_message' => 'ParentNotFound',
            ],
            'noParentForAStaticPropertyWhateverTheCaseOfTheKeyword' => [
                'code' => '<?php
                    class Foo {
                        public static int $x = 1;

                        public function barBar(): int {
                            return PARENT::$x;
                        }
                    }',
                'error_message' => 'ParentNotFound',
            ],
            'coercedClass' => [
                'code' => '<?php
                    class NullableClass {
                    }

                    class NullableBug {
                        /**
                         * @param class-string|null $className
                         * @return object|null
                         */
                        public static function mock($className) {
                            if (!$className) { return null; }
                            return new $className();
                        }

                        /**
                         * @return ?NullableClass
                         */
                        public function returns_nullable_class() {
                            /** @psalm-suppress ArgumentTypeCoercion */
                            return self::mock("NullableClass");
                        }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => ['MixedMethodCall'],
            ],
            'undefinedVariableStaticCall' => [
                'code' => '<?php
                    $foo::bar();',
                'error_message' => 'UndefinedGlobalVariable',
            ],
            'staticCallOnString' => [
                'code' => '<?php
                    class A {
                        public static function bar(): int {
                            return 5;
                        }
                    }
                    $foo = "A";
                    /** @psalm-suppress InvalidStringClass */
                    $b = $foo::bar();',
                'error_message' => 'MixedAssignment',
            ],
            'possiblyNullFunctionCall' => [
                'code' => '<?php
                    $this->foo();',
                'error_message' => 'InvalidScope',
            ],
            'possiblyFalseReference' => [
                'code' => '<?php
                    class A {
                        public function bar(): void {}
                    }

                    $a = rand(0, 1) ? new A : false;
                    $a->bar();',
                'error_message' => 'PossiblyFalseReference',
            ],
            'undefinedParentClass' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress UndefinedClass
                     */
                    class B extends A {}

                    $b = new B();',
                'error_message' => 'MissingDependency - src' . DIRECTORY_SEPARATOR . 'somefile.php:7',
            ],
            'undefinedMethodOnAbstractClassWithUndefinedInterfaceAndSuppressedMissingDependency' => [
                'code' => '<?php
                    abstract class A implements MissingInterface {}

                    function f(A $a): void {
                        $a->foo();
                    }',
                'error_message' => 'UndefinedMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:29',
                'error_levels' => ['UndefinedClass', 'MissingDependency'],
            ],
            'variableMethodCallOnArray' => [
                'code' => '<?php
                    $arr = [];
                    $b = "foo";
                    $arr->$b();',
                'error_message' => 'InvalidMethodCall',
            ],
            'intVarStaticCall' => [
                'code' => '<?php
                    $a = 5;
                    $a::bar();',
                'error_message' => 'UndefinedClass',
            ],
            'staticCallOnGetClassOfAMissingClass' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedClass */
                    function make(): Missing {
                        throw new Exception();
                    }

                    $e = make();
                    $class = get_class($e);
                    $class::boot();',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:21',
            ],
            'staticCallOnGetClassOfAMissingClassOrAKnownClassString' => [
                'code' => '<?php
                    class A {
                        public static function boot(): void {}
                    }

                    /** @psalm-suppress UndefinedClass */
                    function make(): Missing {
                        throw new Exception();
                    }

                    $e = make();
                    $class = rand(0, 1) ? get_class($e) : A::class;
                    $class::boot();',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:13:21',
            ],
            'intVarNewCall' => [
                'code' => '<?php
                    $a = 5;
                    new $a();',
                'error_message' => 'UndefinedClass',
            ],
            'invokeTypeMismatch' => [
                'code' => '<?php
                    class A {
                        public function __invoke(string $p): void {}
                    }

                    $q = new A;
                    $q(1);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'explicitInvokeTypeMismatch' => [
                'code' => '<?php
                    class A {
                        public function __invoke(string $p): void {}
                    }
                    (new A)->__invoke(1);',
                'error_message' => 'InvalidScalarArgument',
            ],
            'undefinedMethodPassedAsArg' => [
                'code' => '<?php
                    class A {
                        public function __call(string $method, array $args) {}
                    }

                    $q = new A;
                    $q->foo(bar());',
                'error_message' => 'UndefinedFunction',
            ],
            'undefinedMethodPassedAsArgOnPossiblyInvalidCallee' => [
                'code' => '<?php
                    class A {
                        public function __call(string $method, array $args) {}
                    }

                    /** @param A|int $q */
                    function f($q): void {
                        $q->foo(bar());
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'noIntersectionMethod' => [
                'code' => '<?php
                    interface A {}
                    interface B {}

                    /** @param B&A $p */
                    function f($p): void {
                        $p->zugzug();
                    }',
                'error_message' => 'UndefinedInterfaceMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:29 - Method (B&A)::zugzug does not exist',
            ],
            'noInstanceCallAsStatic' => [
                'code' => '<?php
                    class C {
                        public function foo() : void {}
                    }

                    (new C)::foo();',
                'error_message' => 'InvalidStaticInvocation',
            ],
            'noExceptionOnMissingClass' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedClass */
                    class A
                    {
                        /** @var class-string<Foo> */
                        protected $bar;

                        public function foo(string $s): void
                        {
                            $bar = $this->bar;
                            $bar::baz();
                        }
                    }',
                'error_message' => 'MissingConstructor',
            ],
            'checkMixedMethodCallStaticMethodCallArg' => [
                'code' => '<?php
                    class B {}
                    /** @param mixed $a */
                    function foo($a) : void {
                        /** @psalm-suppress MixedMethodCall */
                        $a->bar(B::bat());
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'complainAboutUndefinedPropertyOnMixedCall' => [
                'code' => '<?php
                    class C {
                        /** @param mixed $a */
                        public function foo($a) : void {
                            /** @psalm-suppress MixedMethodCall */
                            $a->bar($this->d);
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch',
            ],
            'complainAboutUndefinedPropertyOnMixedCallConcatOp' => [
                'code' => '<?php
                    class A {
                        /**
                         * @psalm-suppress MixedMethodCall
                         */
                        public function foo(object $a) : void {
                            $a->bar("bat" . $this->baz);
                        }
                    }',
                'error_message' => 'UndefinedThisPropertyFetch',
            ],
            'alreadyHasmethod' => [
                'code' => '<?php
                    class A {
                        public function foo() : void {}
                    }

                    function foo(A $a) : void {
                        if (method_exists($a, "foo")) {
                            $object->foo();
                        }
                    }',
                'error_message' => 'RedundantCondition',
            ],
            'possiblyNullOrMixedArg' => [
                'code' => '<?php
                    class A {
                        /**
                         * @var mixed
                         */
                        public $foo;
                    }

                    function takesString(string $s) : void {}

                    function takesA(?A $a) : void {
                        /**
                         * @psalm-suppress PossiblyNullPropertyFetch
                         * @psalm-suppress MixedArgument
                         */
                        takesString($a->foo);
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'callOnVoid' => [
                'code' => '<?php
                    class A {
                        public function foo(): void {}
                    }

                    $p = new A();
                    $p->foo()->bar();',
                'error_message' => 'NullReference',
            ],
            'dateTimeNullFirstArg' => [
                'code' => '<?php
                    $date = new DateTime(null);',
                'error_message' => 'NullArgument',
            ],
            'noCrashOnGetClassMethodCall' => [
                'code' => '<?php
                    class User {
                        /**
                         * @psalm-suppress MixedArgument
                         */
                        public function give(): void{
                            /** @var mixed */
                            $model = null;
                            $class = \get_class($model);
                            $class::foo();
                        }
                    }',
                'error_message' => 'InvalidStringClass',
            ],
            'preventAbstractMethodCall' => [
                'code' => '<?php
                    abstract class Base {
                        public static function callAbstract() : void {
                            static::bar();
                        }

                        abstract static function bar() : void;
                    }

                    Base::bar();',
                'error_message' => 'AbstractMethodCall',
            ],
            'abstractMethodCallThroughSelf' => [
                'code' => '<?php
                    abstract class Base {
                        abstract public static function bar(): void;

                        public static function callAbstract(): void { self::bar(); }
                    }',
                'error_message' => 'AbstractMethodCall',
            ],
            'abstractInstanceMethodCallThroughSelf' => [
                'code' => '<?php
                    abstract class Base {
                        abstract public function bar(): int;

                        public function callAbstract(): int { return self::bar(); }
                    }',
                'error_message' => 'AbstractMethodCall',
            ],
            'abstractMethodCallThroughParent' => [
                'code' => '<?php
                    abstract class Base {
                        abstract public function bar(): int;
                    }

                    final class Child extends Base {
                        public function bar(): int { return parent::bar(); }
                    }',
                'error_message' => 'AbstractMethodCall - src' . DIRECTORY_SEPARATOR
                    . 'somefile.php:7:61 - Cannot call an abstract method Base::bar directly',
            ],
            'abstractMethodCallOfANamedAncestor' => [
                'code' => '<?php
                    abstract class Base {
                        abstract public static function bar(): int;
                    }

                    final class Child extends Base {
                        public static function bar(): int { return Base::bar(); }
                    }',
                'error_message' => 'AbstractMethodCall',
            ],
            'abstractMethodCallableThroughParent' => [
                'code' => '<?php
                    abstract class Base {
                        abstract public function bar(): int;
                    }

                    final class Child extends Base {
                        public function bar(): int { return (parent::bar(...))(); }
                    }',
                'error_message' => 'AbstractMethodCall',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callNamingItsOwnClassDoesNotReturnTheStaticOfTheCaller' => [
                'code' => '<?php
                    class A {
                        final public function __construct() {}

                        public static function make(): static { return new static(); }

                        public static function named(): static { return A::make(); }
                    }',
                'error_message' => 'LessSpecificReturnStatement',
            ],
            'namedAncestorCallOnThisChecksTheTemplatesOfTheCallingClass' => [
                'code' => '<?php
                    /** @template T */
                    class Box {
                        /** @param T $value */
                        public function set(mixed $value): void {}
                    }

                    /** @extends Box<int> */
                    final class IntBox extends Box {
                        public function reset(): void { Box::set("a"); }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'undefinedStaticMethodOfATemplateBoundedByATemplate' => [
                'code' => '<?php
                    class A {}

                    /**
                     * @template T of A
                     * @template U of T
                     * @param U $object
                     */
                    function foo($object): void {
                        $object::bar();
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'tooManyArgumentsToStatic' => [
                'code' => '<?php
                    class A {
                        public static function fooFoo(int $a): void {}
                    }

                    A::fooFoo(5, "dfd");',
                'error_message' => 'TooManyArguments',
            ],
            'pdoStatementSetFetchModeClassPropsLateWithoutClass' => [
                'code' => '<?php
                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE);
                    }',
                'error_message' => 'TooFewArguments',
            ],
            'pdoStatementSetFetchModeClassPropsLateInvalidConstructorArgs' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE, Foo::class, "a");
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'pdoStatementSetFetchModeClassTypeWithClass' => [
                'code' => '<?php
                    final class Foo {}

                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_CLASS | PDO::FETCH_CLASSTYPE, Foo::class);
                    }',
                'error_message' => 'TooManyArguments',
            ],
            'pdoStatementSetFetchModeAssocWithArgument' => [
                'code' => '<?php
                    /** @param PDOStatement<mixed> $stmt */
                    function set_mode(PDOStatement $stmt): void {
                        $stmt->setFetchMode(PDO::FETCH_ASSOC, 1);
                    }',
                'error_message' => 'TooManyArguments',
            ],
            'tooFewArgumentsToStatic' => [
                'code' => '<?php
                    class A {
                        public static function fooFoo(int $a): void {}
                    }

                    A::fooFoo();',
                'error_message' => 'TooFewArguments',
            ],
            'tooManyArgumentsToInstance' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(int $a): void {}
                    }

                    (new A)->fooFoo(5, "dfd");',
                'error_message' => 'TooManyArguments',
            ],
            'tooManyArgumentsToAMethodOfALaterMemberOfAnIntersection' => [
                'code' => '<?php
                    interface I {}

                    final class A {
                        public function fooFoo(int $a): void {}
                    }

                    /** @param I&A $a */
                    function f(object $a): void {
                        $a->fooFoo(5, "dfd");
                    }',
                'error_message' => 'TooManyArguments',
            ],
            'protectedMethodOfANativeClass' => [
                'code' => '<?php
                    /** @param SplMinHeap<int> $heap */
                    function f(SplMinHeap $heap): int {
                        return $heap->compare(1, 2);
                    }',
                'error_message' => 'InaccessibleMethod',
            ],
            'deprecatedMethodOfClassNamedLikeABuiltinOneIsReported' => [
                'code' => '<?php
                    final class Normalizer {
                        /** @deprecated */
                        public function getRawDecomposition(string $s): string {
                            return $s;
                        }
                    }

                    (new Normalizer())->getRawDecomposition("a");',
                'error_message' => 'DeprecatedMethod',
            ],
            'privateCallablePassedToMethodOfClassNamedLikeABuiltinOneIsNotAccessible' => [
                'code' => '<?php
                    final class Collator {
                        public function sort(callable $c): bool {
                            return (bool) $c();
                        }
                    }

                    final class A {
                        private function m(): bool {
                            return true;
                        }

                        public function run(): bool {
                            return (new Collator())->sort([$this, "m"]);
                        }
                    }',
                'error_message' => 'InvalidArgument',
            ],
            'tooFewArgumentsToInstance' => [
                'code' => '<?php
                    class A {
                        public function fooFoo(int $a): void {}
                    }

                    (new A)->fooFoo();',
                'error_message' => 'TooFewArguments',
            ],
            'getterAutomagicOverridden' => [
                'code' => '<?php
                    class A {
                        /** @var string|null */
                        public $a;

                        /** @return string|null */
                        function getA() {
                            return $this->a;
                        }
                    }

                    class AChild extends A {
                        function getA() {
                            return rand(0, 1) ? $this->a : null;
                        }
                    }

                    function foo(A $a) : void {
                        if ($a->getA() !== null) {
                            echo strlen($a->getA());
                        }
                    }

                    foo(new AChild());',
                'error_message' => 'PossiblyNullArgument',
            ],
            'getterAutomagicOverriddenWithAssertion' => [
                'code' => '<?php
                    class A {
                        /** @var string|null */
                        public $a;

                        /** @psalm-assert-if-true string $this->a */
                        function hasA() {
                            return is_string($this->a);
                        }

                        /** @return string|null */
                        function getA() {
                            return $this->a;
                        }
                    }

                    class AChild extends A {
                        function getA() {
                            return rand(0, 1) ? $this->a : null;
                        }
                    }

                    function foo(A $a) : void {
                        if ($a->hasA()) {
                            echo strlen($a->getA());
                        }
                    }

                    foo(new AChild());',
                'error_message' => 'PossiblyNullArgument',
            ],
            'checkVariableInUnknownClassConstructor' => [
                'code' => '<?php
                    /** @psalm-suppress UndefinedClass */
                    new Missing($class_arg);',
                'error_message' => 'PossiblyUndefinedVariable',
            ],
            'resultOfACallGivenAnObjectIsNotMemoized' => [
                'code' => '<?php
                    final class Key {
                        public string $name = "";
                    }

                    final class Translations {
                        /** @param array<string, string> $translations */
                        public function __construct(private array $translations) {}

                        /** @psalm-capabilities read-props */
                        public function get(Key $key): ?string {
                            return $this->translations[$key->name] ?? null;
                        }
                    }

                    function f(Translations $t, Key $key): string {
                        if ($t->get($key) !== null) {
                            $key->name = "de";
                            return $t->get($key);
                        }
                        return "none";
                    }',
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getterThatChangesOnTheSecondReceiverIsNotMemoized' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function __construct(private ?int $size) {}
                        /** @psalm-mutation-free */
                        public function size(): ?int { return $this->size; }
                    }
                    final class Stream {
                        public function size(): ?int { return random_int(0, 1) ?: null; }
                    }

                    
                    function f(Text|Stream $t): int {
                        return $t->size() !== null ? $t->size() : 0;
                    }
                PHP,
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getterThatChangesOnTheFirstReceiverIsNotMemoized' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function __construct(private ?int $size) {}
                        /** @psalm-mutation-free */
                        public function size(): ?int { return $this->size; }
                    }
                    final class Stream {
                        public function size(): ?int { return random_int(0, 1) ?: null; }
                    }

                    
                    function f(Stream|Text $t): int {
                        return $t->size() !== null ? $t->size() : 0;
                    }
                PHP,
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getterThatChangesOnABoundOfATemplateIsNotMemoized' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function __construct(private ?int $size) {}
                        /** @psalm-mutation-free */
                        public function size(): ?int { return $this->size; }
                    }
                    final class Stream {
                        public function size(): ?int { return random_int(0, 1) ?: null; }
                    }

                    /**
                     * @template T of Text|Stream
                     * @param T $t
                     */
                    function f(object $t): int {
                        return $t->size() !== null ? $t->size() : 0;
                    }
                PHP,
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'getterThatIsMagicOnAReceiverIsNotMemoized' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function __construct(private ?int $size) {}
                        /** @psalm-mutation-free */
                        public function size(): ?int { return $this->size; }
                    }
                    /** @method ?int size() */
                    final class Stream {
                        public function __call(string $name, array $args): mixed { return random_int(0, 1) ?: null; }
                    }

                    
                    function f(Text|Stream $t): int {
                        return $t->size() !== null ? $t->size() : 0;
                    }
                PHP,
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'callOfAnUnknownMethodOnNull' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function id(int $i = 0): int { return $i; }
                    }
                    final class Blank {}

                    function f(Text $t, string $name): void {
                        $t = null;
                        $t->$name();
                    }
                PHP,
                'error_message' => 'NullReference',
                'error_levels' => ['MixedMethodCall'],
                'php_version' => '8.0',
            ],
            'callOfAnUnknownMethodOnAPossiblyNullReceiver' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function id(int $i = 0): int { return $i; }
                    }
                    final class Blank {}

                    function f(Text|null $t, string $name): void {
                        $t->$name();
                    }
                PHP,
                'error_message' => 'PossiblyNullReference',
                'error_levels' => ['MixedMethodCall'],
                'php_version' => '8.0',
            ],
            'callOfAnUnknownMethodOnAPossiblyFalseReceiver' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function id(int $i = 0): int { return $i; }
                    }
                    final class Blank {}

                    function f(Text|false $t, string $name): void {
                        $t->$name();
                    }
                PHP,
                'error_message' => 'PossiblyFalseReference',
                'error_levels' => ['MixedMethodCall'],
                'php_version' => '8.0',
            ],
            'tooManyArgumentsOfAMethodMissingOnAnotherReceiver' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function id(int $i = 0): int { return $i; }
                    }
                    final class Blank {}

                    function f(Text|Blank $t, string $name): void {
                        $t->id(1, 2);
                    }
                PHP,
                'error_message' => 'TooManyArguments',
                'error_levels' => ['PossiblyUndefinedMethod'],
                'php_version' => '8.0',
            ],
            'getterThatChangesOnAnotherMemberOfAnIntersectionIsNotMemoized' => [
                'code' => <<<'PHP'
                    <?php
                    final class Text {
                        public function __construct(private ?int $size) {}
                        /** @psalm-mutation-free */
                        public function size(): ?int { return $this->size; }
                    }
                    interface Named {}
                    class Stream {
                        public function size(): ?int { return random_int(0, 1) ?: null; }
                    }

                    /** @param Text|(Named&Stream) $t */
                    function f(object $t): int {
                        return $t->size() !== null ? $t->size() : 0;
                    }
                PHP,
                'error_message' => 'NullableReturnStatement',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'unchainedInferredInferredMutationFreeMethodCallDontMemoize' => [
                'code' => '<?php
                    class SomeClass {
                        private ?int $int;

                        public function __construct() {
                            $this->int = 1;
                        }

                        public function getInt(): ?int {
                            return $this->int;
                        }
                    }

                    function printInt(int $int): void {
                        echo $int;
                    }

                    $obj = new SomeClass();

                    if ($obj->getInt() !== null) {
                        printInt($obj->getInt());
                    }',
                'error_message' => 'PossiblyNullArgument',
            ],
            'getterTypeInferringWithChange' => [
                'code' => '<?php
                    class A {
                        /** @var int|string|null */
                        public $val;

                        /** @return int|string|null */
                        final public function getValue() {
                            return $this->val;
                        }
                    }

                    $a = new A();

                    if (is_string($a->getValue())) {
                        $a->val = 5;
                        echo strlen($a->getValue());
                    }',
                'error_message' => 'InvalidScalarArgument',
            ],
            'possiblyNullReferenceInInvokedCall' => [
                'code' => '<?php
                    interface Location {
                        public function getId(): int;
                    }

                    /** @psalm-immutable */
                    interface Application {
                        public function getLocation(): ?Location;
                    }

                    interface TakesId {
                        public function __invoke(int $location): int;
                    }

                    function f(TakesId $takesId, Application $application): void {
                       ($takesId)($application->getLocation()->getId());
                    }',
                'error_message' => 'PossiblyNullReference',
            ],
            'nullsafeShortCircuitInVariable' => [
                'code' => '<?php
                    interface Bar {
                        public function doBaz(): void;
                    }
                    interface Foo {
                        public function getBar(): Bar;
                    }
                    function fooOrNull(): ?Foo {
                        return null;
                    }
                    $a = fooOrNull()?->getBar();
                    $a->doBaz();',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainReportsNullReturnedByLaterMethod' => [
                'code' => '<?php
                    abstract class B {
                        abstract public function maybeB(): ?B;
                        abstract public function next(): self;
                    }
                    abstract class A {
                        abstract public function nullableB(): ?B;
                    }

                    function f(A $a): void {
                        $a->nullableB()?->maybeB()->next();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainReportsNullReturnedByMethodAfterShortCircuit' => [
                'code' => '<?php
                    abstract class C {
                        abstract public function c(): int;
                    }
                    abstract class B {
                        abstract public function maybe(): ?C;
                    }
                    abstract class A {
                        abstract public function b(): B;
                    }

                    function f(?A $a): void {
                        $a?->b()->maybe()->c();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainWithSeveralHopsReportsNullReturnedByACallWithArguments' => [
                'code' => '<?php
                    abstract class C {
                        abstract public function c(): int;
                    }
                    abstract class B {
                        abstract public function maybe(int $x): ?C;
                    }
                    abstract class A {
                        public ?B $b = null;
                    }

                    function f(?A $a): void {
                        $a?->b?->maybe(1)->c();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainWithSeveralHopsReportsNullReturnedByACallWithArgumentsInALaterLoopPass' => [
                'code' => '<?php
                    abstract class C {
                        abstract public function c(): int;
                    }
                    abstract class B {
                        abstract public function with(int $x): C;
                    }
                    abstract class MaybeB {
                        abstract public function with(int $x): ?C;
                    }
                    abstract class A {
                        public ?B $b = null;
                    }
                    abstract class MaybeA {
                        public ?MaybeB $b = null;
                    }

                    function f(?A $a, ?MaybeA $maybe): void {
                        for ($i = 0; $i < 2; $i++) {
                            $a?->b?->with(1)->c();
                            $a = $maybe;
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainReportsStaticCallOnTheResultOfAVoidMethod' => [
                'code' => '<?php
                    abstract class B {
                        abstract public function run(int $x): void;
                    }

                    function f(?B $b): void {
                        $b?->run(1)::done();
                    }',
                'error_message' => 'UndefinedClass',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainWithSeveralHopsReportsStaticCallOnTheResultOfAVoidMethod' => [
                'code' => '<?php
                    abstract class B {
                        abstract public function run(int $x): void;
                    }
                    abstract class A {
                        public ?B $b = null;
                    }

                    function f(?A $a): void {
                        $a?->b?->run(1)::done();
                    }',
                'error_message' => 'UndefinedClass',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainReportsNullValueOfATemplate' => [
                'code' => '<?php
                    abstract class C {
                        abstract public function c(): int;
                    }
                    abstract class B {
                        /**
                         * @template U
                         * @param U $u
                         * @return U
                         */
                        abstract public function id(mixed $u): mixed;
                    }

                    /**
                     * @template T of array<string, C|null>
                     * @param value-of<T> $value
                     */
                    function f(?B $b, mixed $value): void {
                        $b?->id($value)->c();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainIdenticalToAPossiblyNullValueOfATemplateDoesNotNarrowTheReceiver' => [
                'code' => '<?php
                    final class Box {
                        public ?int $size = null;
                        public function get(): self { return $this; }
                    }

                    /**
                     * @template T of array<string, int|null>
                     * @param value-of<T> $size
                     */
                    function f(?Box $box, mixed $size): void {
                        if ($box?->size === $size) {
                            $box->get();
                        }
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainWithSeveralHopsReportsNullValueOfATemplate' => [
                'code' => '<?php
                    abstract class C {
                        abstract public function c(): int;
                    }
                    abstract class B {
                        /**
                         * @template U
                         * @param U $u
                         * @return U
                         */
                        abstract public function id(mixed $u): mixed;
                    }
                    abstract class A {
                        public ?B $b = null;
                    }

                    /**
                     * @template T of array<string, C|null>
                     * @param value-of<T> $value
                     */
                    function f(?A $a, mixed $value): void {
                        $a?->b?->id($value)->c();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainReportsNullArrayElementMethodCall' => [
                'code' => '<?php
                    abstract class C {
                        abstract public function c(): int;
                    }
                    abstract class B {
                        /** @return array{C|null} */
                        abstract public function nullableItems(): array;
                    }
                    abstract class A {
                        abstract public function b(): B;
                    }

                    function f(?A $a): void {
                        $a?->b()->nullableItems()[0]->c();
                    }',
                'error_message' => 'PossiblyNullReference',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainReportsNullPropertyFetch' => [
                'code' => '<?php
                    abstract class C {
                        public int $id = 0;
                    }
                    abstract class B {
                        public ?C $nullableProp = null;
                    }
                    abstract class A {
                        abstract public function b(): B;
                    }

                    function f(?A $a): void {
                        $a?->b()->nullableProp->id;
                    }',
                'error_message' => 'PossiblyNullPropertyFetch',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainReportsNullNestedArrayAccess' => [
                'code' => '<?php
                    abstract class B {
                        /** @return array{array{int}|null} */
                        abstract public function nullableNested(): array;
                    }
                    abstract class A {
                        abstract public function b(): B;
                    }

                    function f(?A $a): void {
                        $a?->b()->nullableNested()[0][0];
                    }',
                'error_message' => 'PossiblyNullArrayAccess',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainReportsNullReturnedByMethodUsedAsClass' => [
                'code' => '<?php
                    abstract class C {
                        abstract public static function done(): int;
                    }
                    abstract class A {
                        abstract public function maybe(): ?C;
                    }

                    function f(?A $a): void {
                        $a?->maybe()::done();
                    }',
                'error_message' => 'UndefinedClass',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'nullsafeChainReportsPossiblyUndefinedArrayElementInCoalesce' => [
                'code' => '<?php
                    interface C {
                        public function c(): int;
                    }
                    interface B {
                        /** @return array{0?: C} */
                        public function optionalItems(): array;
                    }
                    interface A {
                        public function b(): B;
                    }

                    function f(?A $a): int {
                        return $a?->b()->optionalItems()[0]->c() ?? 0;
                    }',
                'error_message' => 'PossiblyUndefinedArrayOffset',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'undefinedMethodOnParentCallWithMethodExistsOnSelf' => [
                'code' => '<?php
                    class A {}
                    class B extends A {
                        public function foo(): string {
                            return parent::foo();
                        }
                    }',
                'error_message' => 'UndefinedMethod',
            ],
            'incorrectCallableParamDefault' => [
                'code' => '<?php
                    class A {
                        public function foo(callable $_a = "strlen"): void {}
                    }
                ',
                'error_message' => 'InvalidParamDefault',
            ],
            'stdClassConstructorHasNoParameters' => [
                'code' => <<<'PHP'
                    <?php
                    $a = new stdClass(5);
                PHP,
                'error_message' => 'TooManyArguments',
            ],
            'firstClassCallableWithUnknownStaticMethod' => [
                'code' => <<<'PHP'
                    <?php
                    class A {}
                    $_a = A::foo(...);
                PHP,
                'error_message' => 'UndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableWithUnknownInstanceMethod' => [
                'code' => <<<'PHP'
                    <?php
                    class A {}
                    $_a = (new A)->foo(...);
                PHP,
                'error_message' => 'UndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPrivateStaticMethodOutsideTheClass' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        private static function priv(): int { return 1; }
                    }

                    $_f = A::priv(...);
                    PHP,
                'error_message' => 'InaccessibleMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:7 - Cannot access private method A::priv',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAProtectedStaticMethodOutsideTheClass' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        protected static function prot(): int { return 1; }
                    }

                    function f(): void {
                        A::prot(...);
                    }
                    PHP,
                'error_message' => 'InaccessibleMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:5 - Cannot access protected method A::prot',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPrivateStaticMethodOfTheParent' => [
                'code' => <<<'PHP'
                    <?php
                    class A {
                        private static function priv(): int { return 1; }
                    }

                    final class B extends A {
                        public static function get(): Closure {
                            return parent::priv(...);
                        }
                    }
                    PHP,
                'error_message' => 'InaccessibleMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:16 - Cannot access private method A::priv from context B',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPrivateStaticMethodOfATraitOutsideTheClass' => [
                'code' => <<<'PHP'
                    <?php
                    trait T {
                        private static function priv(): int { return 1; }
                    }

                    final class A {
                        use T;
                    }

                    $_f = A::priv(...);
                    PHP,
                'error_message' => 'InaccessibleMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:10:7 - Cannot access private method A::priv',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPrivateStaticMethodOnAClassString' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        private static function priv(): int { return 1; }
                    }

                    /** @param class-string<A> $class */
                    function f(string $class): Closure {
                        return $class::priv(...);
                    }
                    PHP,
                'error_message' => 'InaccessibleMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:12 - Cannot access private method A::priv',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfAPrivateStaticMethodAsAnArgument' => [
                'code' => <<<'PHP'
                    <?php
                    final class A {
                        private static function priv(int $i): int { return $i; }
                    }

                    $_r = array_map(A::priv(...), [1, 2]);
                    PHP,
                'error_message' => 'InaccessibleMethod - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:17 - Cannot access private method A::priv',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'staticCallOfAnUndefinedMethodNamedByALiteral' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {}

                    $m = 'foo';
                    Foo::$m();
                PHP,
                'error_message' => 'UndefinedMethod',
            ],
            'instanceCallOfAnUndefinedMethodNamedByALiteral' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {}

                    $m = 'foo';
                    (new Foo())->$m();
                PHP,
                'error_message' => 'UndefinedMethod',
            ],
            'instanceCallOfMethodsNamedByLiteralsOneOfThemUndefined' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public function a(): void {}
                    }

                    $m = random_int(0, 1) ? 'a' : 'foo';
                    (new Foo())->$m();
                PHP,
                'error_message' => 'PossiblyUndefinedMethod',
            ],
            'staticCallOfMethodsNamedByLiteralsChecksTheArgumentsOfEach' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public static function a(string $s): void {}
                        public static function b(int $i): void {}
                    }

                    $m = random_int(0, 1) ? 'a' : 'b';
                    Foo::$m("x");
                PHP,
                'error_message' => 'InvalidScalarArgument',
            ],
            'staticCallOfMethodsNamedByLiteralsOneOfThemEmptyChecksTheArgumentsOfTheOther' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public static function a(int $i): void {}
                    }

                    $m = random_int(0, 1) ? 'a' : '';
                    Foo::$m("x");
                PHP,
                'error_message' => 'InvalidScalarArgument',
            ],
            'instanceCallOfMethodsNamedByLiteralsOneOfThemEmptyChecksTheArgumentsOfTheOther' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public function a(int $i): void {}
                    }

                    $m = random_int(0, 1) ? 'a' : '';
                    (new Foo())->$m("x");
                PHP,
                'error_message' => 'InvalidScalarArgument',
            ],
            'instanceCallOfAPrivateMethodNamedByALiteral' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        private function a(): void {}
                    }

                    $m = 'a';
                    (new Foo())->$m();
                PHP,
                'error_message' => 'InaccessibleMethod',
            ],
            'newOfAMongoServerOrCursorWithAPrivateConstructor' => [
                'code' => '<?php
                    $server = new MongoDB\Driver\Server();
                    $cursor = new MongoDB\Driver\Cursor();',
                'error_message' => 'InaccessibleMethod',
            ],
            'privateMethodOfAParentOnAnObjectOfASubclassOutsideTheParent' => [
                'code' => <<<'PHP'
                    <?php
                    class Shape {
                        private function area(): int { return 1; }
                    }

                    final class Square extends Shape {}

                    echo (new Square())->area();
                    PHP,
                'error_message' => 'UndefinedMethod',
            ],
            'privateMethodOfAGrandparentCalledFromTheParent' => [
                'code' => <<<'PHP'
                    <?php
                    class Shape {
                        private function area(): int { return 1; }
                    }

                    class Square extends Shape {
                        public static function test(SmallSquare $square): int { return $square->area(); }
                    }

                    final class SmallSquare extends Square {}
                    PHP,
                'error_message' => 'UndefinedMethod',
            ],
            'privateStaticMethodOfASubclassCalledFromAParentWithAPrivateOne' => [
                'code' => <<<'PHP'
                    <?php
                    class Shape {
                        private static function count(): int { return 1; }
                        public static function test(SmallSquare $square): int { return $square::count(); }
                    }

                    class Square extends Shape {
                        private static function count(): int { return 2; }
                        public static function run(): int { return self::count(); }
                    }

                    final class SmallSquare extends Square {}
                    PHP,
                'error_message' => 'UndefinedMethod',
            ],
            'privateInstanceMethodOfTheCallingClassCalledStaticallyOnASubclass' => [
                'code' => <<<'PHP'
                    <?php
                    class Shape {
                        private function area(): int { return 1; }
                        public function test(): int { return Square::area(); }
                    }

                    final class Square extends Shape {}
                    PHP,
                'error_message' => 'InvalidStaticInvocation',
            ],
            'argumentOfAPrivateMethodOfTheCallingClassOnAnObjectOfASubclass' => [
                'code' => <<<'PHP'
                    <?php
                    class Shape {
                        private function scale(int $by): int { return $by; }
                        public static function test(Square $square): int { return $square->scale("a"); }
                    }

                    final class Square extends Shape {
                        public function scale(string $by): string { return $by; }
                    }
                    PHP,
                'error_message' => 'InvalidScalarArgument',
            ],
            'privateConstantOfTheCallingClassThroughASubclass' => [
                'code' => <<<'PHP'
                    <?php
                    class Shape {
                        private const SIDES = 1;
                        public static function test(): int { return Square::SIDES; }
                    }

                    final class Square extends Shape {}
                    PHP,
                'error_message' => 'UndefinedConstant',
            ],
            'staticCallOfAnInstanceMethodNamedByALiteral' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public function a(): void {}
                    }

                    $m = 'a';
                    Foo::$m();
                PHP,
                'error_message' => 'InvalidStaticInvocation',
            ],
            'instanceCallOfMethodsNamedByLiteralsOnAReceiverWithNoneOfThem' => [
                'code' => <<<'PHP'
                    <?php
                    final class C {
                        public function a(): void {}
                        public function b(): void {}
                    }
                    final class D {}

                    function f(C|D $o): void {
                        $m = $o instanceof C ? 'a' : 'b';
                        $o->$m();
                    }
                PHP,
                'error_message' => 'PossiblyUndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.0',
            ],
            'instanceCallOnAPossiblyNullReceiverOfAMethodNamedByALiteral' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {
                        public function a(): void {}
                    }

                    function f(?Foo $o): void {
                        $m = 'a';
                        $o->$m();
                    }
                PHP,
                'error_message' => 'PossiblyNullReference',
            ],
            'instanceCallOnAPossiblyNullReceiverOfAMethodNamedByAnEmptyString' => [
                'code' => <<<'PHP'
                    <?php
                    final class Foo {}

                    function f(?Foo $o): void {
                        $o->{''}();
                    }
                PHP,
                'error_message' => 'Cannot call method \'\' on possibly null value',
            ],
            'overrideOfAStubMethodWithATemplateStillChecksTheArgument' => [
                'code' => <<<'PHP'
                    <?php
                    final class MyEnumReflection extends ReflectionEnum
                    {
                        #[\Override]
                        public function isSubclassOf(ReflectionClass|string $class): bool
                        {
                            return false;
                        }
                    }

                    function f(MyEnumReflection $r): bool
                    {
                        return $r->isSubclassOf(new stdClass);
                    }
                PHP,
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
        ];
    }
}
