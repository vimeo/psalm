<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Type;
use Psalm\Type\Union;
use RuntimeException;
use Throwable;

use function array_filter;
use function array_map;
use function array_values;

final class ThrowsAnnotationTest extends TestCase
{
    public function testUndefinedClassAsThrows(): void
    {
        $this->expectExceptionMessage('UndefinedDocblockClass - somefile.php:3:28');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @throws Foo
                 * @psalm-mutation-free
                 */
                function bar() : void {}',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testVoidAsThrowsMeansNothingIsThrown(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                namespace Foo;

                /**
                 * @throws void
                 * @psalm-pure
                 */
                function bar() : int {
                    return 1;
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
        $this->assertSame(0, IssueBuffer::getErrorCount());
    }

    public function testThrowsThatTheBodyCannotThrow(): void
    {
        $this->assertSame(
            [
                'UnusedThrowsDocblock 2: RuntimeException is declared as thrown, but nothing in the body throws it',
                'MissingThrowsDocblock 8: RuntimeException is thrown but not caught - please either catch or add a @throws annotation',
                'UnusedThrowsDocblock 11: RuntimeException is declared as thrown, but nothing in the body throws it',
                'UnusedThrowsDocblock 25: RuntimeException is declared as thrown, but nothing in the body throws it',
                'UnusedThrowsDocblock 46: RuntimeException is declared as thrown, but nothing in the body throws it',
                'UnusedThrowsDocblock 51: RuntimeException is declared as thrown, but nothing in the body throws it',
                'UnusedThrowsDocblock 36: RuntimeException is declared as thrown, but nothing in the body throws it',
            ],
            $this->analyzeThrows('<?php
                /** @throws RuntimeException */
                function increment(int $a): int {
                    return $a + 1;
                }

                function caller(): int {
                    return increment(1);
                }

                /** @throws RuntimeException */
                function catches(): int {
                    try {
                        return throwsIt(1);
                    } catch (RuntimeException) {
                        return 0;
                    }
                }

                /** @throws RuntimeException */
                function callsBuiltins(array $a): int {
                    return count($a) + (new ArrayObject([]))->count() + strlen(implode(",", []));
                }

                /** @throws RuntimeException */
                function createsAClosureItDoesNotCall(): void {
                    $_f = function (): void {};
                }

                final class Counter {
                    /** @throws RuntimeException */
                    public function count(): int {
                        return $this->current() + self::start();
                    }

                    /** @throws RuntimeException */
                    private function current(): int {
                        return 0;
                    }

                    private static function start(): int {
                        return 1;
                    }
                }

                /** @throws RuntimeException */
                function createsAnObjectWithoutConstructor(): stdClass {
                    return new stdClass();
                }

                /** @throws RuntimeException|LogicException */
                function throwsOneOfTwo(int $a): int {
                    if ($a === 0) {
                        throw new LogicException();
                    }
                    return $a;
                }

                /** @throws RuntimeException */
                function throwsIt(int $a): int {
                    if ($a === 0) {
                        throw new RuntimeException();
                    }
                    return $a;
                }'),
        );
    }

    public function testThrowsThatAreAContractOrThatTheBodyMayThrow(): void
    {
        $this->assertSame(
            [
                'MissingThrowsDocblock 14: Exception is thrown but not caught - please either catch or add a @throws annotation',
            ],
            $this->analyzeThrows('<?php
                /** @throws RuntimeException */
                function callsAThrower(): int {
                    return throwsIt(1);
                }

                /** @throws Exception */
                function throwsAChildClass(): void {
                    throw new LogicException();
                }

                /** @throws LogicException */
                function callsWhatMayThrowAParentClass(): void {
                    throwsException();
                }

                /** @throws RuntimeException */
                function callsACallable(callable $c): void {
                    $c();
                }

                /** @throws RuntimeException */
                function callsAMethodOfAMixed(mixed $m): void {
                    /** @psalm-suppress MixedMethodCall */
                    $m->go();
                }

                /** @throws RuntimeException */
                function includes(): void {
                    /** @psalm-suppress MissingFile */
                    include "missing.php";
                }

                /** @psalm-suppress ClassMustBeFinal */
                class Repository {
                    /** @throws RuntimeException */
                    public function find(): void {}
                }

                abstract class Base {
                    /** @throws RuntimeException */
                    abstract public function run(): void;
                }

                interface Runner {
                    /** @throws RuntimeException */
                    public function run(): void;
                }

                trait Finds {
                    /** @throws RuntimeException */
                    public function findOne(): void {}
                }

                /** @throws Exception */
                function throwsException(): void {
                    throw new Exception();
                }

                /** @throws RuntimeException */
                function throwsIt(int $a): int {
                    if ($a === 0) {
                        throw new RuntimeException();
                    }
                    return $a;
                }'),
        );
    }

    public function testThrowsThatTheBodyMayThrowWithoutCollectingThem(): void
    {
        $this->assertSame(
            [],
            $this->analyzeThrows('<?php
                /** @throws JsonException */
                function decode(string $s): mixed {
                    return json_decode($s, true, 512, JSON_THROW_ON_ERROR);
                }

                /** @throws Exception */
                function token(): string {
                    return bin2hex(random_bytes(16));
                }

                /** @throws Exception */
                function parse(string $s): DateTimeImmutable {
                    return new DateTimeImmutable($s);
                }

                /**
                 * @param list<int> $ids
                 * @return list<int>
                 * @throws RuntimeException
                 */
                function loadAll(array $ids): array {
                    return mapAll(fn(int $id): int => find($id), $ids);
                }

                /**
                 * @param callable(int): int $f
                 * @param list<int> $ids
                 * @return list<int>
                 */
                function mapAll(callable $f, array $ids): array {
                    $out = [];
                    foreach ($ids as $id) {
                        $out[] = $f($id);
                    }
                    return $out;
                }

                /** @throws RuntimeException */
                function find(int $id): int {
                    if ($id < 0) {
                        throw new RuntimeException();
                    }
                    return $id;
                }

                /** @throws RuntimeException */
                function import(): void {
                    try {
                        find(1);
                    } catch (Throwable $e) {
                        /** @psalm-suppress MissingThrowsDocblock */
                        throw $e;
                    }
                }

                /** @method void run() */
                final class Proxy {
                    /** @throws RuntimeException */
                    public function __call(string $name, array $args): void {
                        throw new RuntimeException();
                    }
                }

                /** @throws RuntimeException */
                function go(Proxy $p): void {
                    $p->run();
                }

                final class Money {
                    /** @throws RuntimeException */
                    public function __toString(): string {
                        throw new RuntimeException();
                    }
                }

                /** @throws RuntimeException */
                function label(Money $m): string {
                    return (string) $m;
                }

                final class ProjectRunner {
                    public function run(): void {}
                }

                /** @psalm-suppress MissingThrowsDocblock */
                final class QuietRunner {
                    public function run(): void {
                        throw new RuntimeException();
                    }
                }

                /** @throws RuntimeException */
                function runEither(ProjectRunner|QuietRunner $r): void {
                    $r->run();
                }

                /** @throws RuntimeException */
                function runQuietThenProject(QuietRunner|ProjectRunner $r): void {
                    $r->run();
                }'),
        );
    }

    public function testThrowsOfAnExceptionTheConfigIgnoresAreNotReported(): void
    {
        Config::getInstance()->ignored_exceptions_and_descendants['LogicException'] = true;

        $this->assertSame(
            [
                'UnusedThrowsDocblock 8: RuntimeException is declared as thrown, but nothing in the body throws it',
            ],
            $this->analyzeThrows('<?php
                function validate(int $x): void {
                    if ($x < 0) {
                        throw new InvalidArgumentException();
                    }
                }

                /** @throws InvalidArgumentException|RuntimeException */
                function api(int $x): void {
                    validate($x);
                }

                /** @throws Exception */
                function apiOfAParentClass(int $x): void {
                    validate($x);
                }'),
        );
    }

    public function testThrowsThatTheBodyCannotThrowAreNotReportedWithoutCheckForThrowsDocblock(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /** @throws RuntimeException */
                function increment(int $a): int {
                    return $a + 1;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
        $this->assertSame(0, IssueBuffer::getErrorCount());
    }

    public function testThrowNewUnknownClass(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @template T of object
                 * @template U of T
                 * @param class-string $class
                 * @param class-string<T> $parent_class
                 * @param class-string<U> $child_class
                 * @param array<string, mixed> $config
                 */
                function f(string $class, string $parent_class, string $child_class, array $config): void {
                    if (rand(0, 1)) {
                        throw new $class("message");
                    }
                    if (rand(0, 1)) {
                        throw new $parent_class("message");
                    }
                    if (rand(0, 1)) {
                        throw new $child_class("message");
                    }
                    throw new $config["exception"]("message");
                }',
        );

        $this->testConfig->setCustomErrorLevel('MixedMethodCall', Config::REPORT_SUPPRESS);
        $this->analyzeFile('somefile.php', new Context());
        $this->assertSame(0, IssueBuffer::getErrorCount());
    }

    public function testThrowNewIntersectionWithAClassThatIsNotThrowable(): void
    {
        $this->expectExceptionMessage('InvalidThrow');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @template T of object
                 * @param T&stdClass $object
                 * @psalm-suppress MixedMethodCall
                 */
                function f(object $object): void {
                    throw new $object();
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testThrowAnObject(): void
    {
        $this->expectExceptionMessage('InvalidThrow');
        $this->expectException(CodeException::class);

        $this->addFile('somefile.php', '<?php function f(object $o): void { throw $o; }');
        $this->analyzeFile('somefile.php', new Context());
    }

    public function testNonThrowableClassAsThrows(): void
    {
        $this->expectExceptionMessage('InvalidThrow');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo {}

                /**
                 * @throws Foo
                 * @psalm-mutation-free
                 */
                function bar() : void {}',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testSelfStaticAndParentOfANonThrowableClassAsThrows(): void
    {
        $this->assertSame(
            [
                'InvalidThrow 5: Class supplied for @throws Foo does not implement Throwable',
                'InvalidThrow 8: Class supplied for @throws Foo does not implement Throwable',
                'InvalidThrow 13: Class supplied for @throws Foo does not implement Throwable',
            ],
            $this->analyzeThrows('<?php
                class Foo {
                    /**
                     * @return void
                     * @throws self */
                    public function a() {}

                    /** @throws static */
                    public function b(): void {}
                }

                class Bar extends Foo {
                    /** @throws parent */
                    public function c(): void {}
                }'),
        );
    }

    public function testSelfStaticAndParentCoverWhatTheMethodThrows(): void
    {
        $this->assertSame(
            [
                'MissingThrowsDocblock 33: Base is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
            ],
            $this->analyzeThrows('<?php
                class Base extends Exception {
                    /** @throws self */
                    public static function a(): void {
                        throw new self();
                    }

                    /** @throws static */
                    public static function b(): void {
                        throw new self();
                    }
                }

                class Child extends Base {
                    /** @throws parent */
                    public static function c(): void {
                        throw new Base();
                    }
                }

                trait CreatesItself {
                    /** @throws self */
                    public static function create(): void {
                        throw new self();
                    }
                }

                class UsesTrait extends Exception {
                    use CreatesItself;
                }

                function caller(): void {
                    Base::a();
                }

                /** @throws Base */
                function declaringCaller(): void {
                    Base::a();
                    Base::b();
                    Child::c();
                }'),
        );
    }

    public function testAliasAsThrowsCoversTheClassAndItsChildren(): void
    {
        $this->assertSame(
            [],
            $this->analyzeThrows('<?php
                class NewError extends Exception {}
                class ChildError extends NewError {}
                class_alias(NewError::class, OldError::class);

                /** @throws OldError */
                function throwsTheClass(): void {
                    throw new NewError();
                }

                /** @throws OldError */
                function throwsAChild(): void {
                    throw new ChildError();
                }'),
        );
    }

    public function testAliasDeclaredByTheCalleeIsTheClassItNames(): void
    {
        $this->assertSame(
            [
                'MissingThrowsDocblock 24: NewError is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
            ],
            $this->analyzeThrows('<?php
                class NewError extends Exception {}
                class_alias(NewError::class, OldError::class);

                /** @throws OldError */
                function callee(): void {
                    throw new OldError();
                }
                /** @throws OldError */
                function declaresTheAlias(): void {
                    callee();
                }
                /** @throws NewError */
                function declaresTheClass(): void {
                    callee();
                }
                function catchesTheClass(): void {
                    try { callee(); } catch (NewError $_) {}
                }
                function catchesTheAlias(): void {
                    try { callee(); } catch (OldError $_) {}
                }
                function declaresNothing(): void {
                    callee();
                }'),
        );
    }

    public function testTypeAliasAsThrowsStandsForTheClassesOfItsType(): void
    {
        $this->assertSame(
            [
                'UnusedThrowsDocblock 12: LogicException is declared as thrown, but nothing in the body throws it',
                'UnusedThrowsDocblock 12: RangeException is declared as thrown, but nothing in the body throws it',
                'MissingThrowsDocblock 24: LogicException is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
                'MissingThrowsDocblock 24: RangeException is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
            ],
            $this->analyzeThrows('<?php
                /**
                 * @psalm-type Failure = LogicException|RangeException
                 * @psalm-type AnyFailure = Failure|ErrorException
                 */
                final class A {
                    /** @throws Failure */
                    public static function fail(bool $b): void {
                        throw $b ? new LogicException() : new RangeException();
                    }

                    /** @throws AnyFailure */
                    public static function failOtherwise(): void {
                        throw new ErrorException();
                    }

                    /** @throws ErrorException|Failure */
                    public static function failBoth(): void {
                        self::fail(true);
                        self::failOtherwise();
                    }

                    public static function declaresNothing(): void {
                        self::fail(true);
                    }
                }'),
        );
    }

    public function testTypeAliasOfAnIntersectionAsThrows(): void
    {
        $this->assertSame(
            [],
            $this->analyzeThrows('<?php
                interface Marker {}
                class MarkedError extends Exception implements Marker {}

                /** @psalm-type Failure = Marker&Throwable */
                final class A {
                    /** @throws Failure */
                    public function fail(): void {
                        throw new MarkedError();
                    }
                }'),
        );
    }

    public function testUnionInAnIntersectionAsThrowsIsIntersectedAsAWhole(): void
    {
        $this->assertSame(
            [],
            $this->analyzeThrows('<?php
                interface MarkerA {}
                interface MarkerB {}
                class MarkedError extends Exception implements MarkerA {}

                /**
                 * @psalm-type Marker = MarkerA|MarkerB
                 * @psalm-type Nullable = MarkerA|null
                 */
                final class A {
                    /** @throws Nullable&Throwable */
                    public function nullable(): void {
                        throw new MarkedError();
                    }

                    /** @throws Marker&Throwable */
                    public function alias(): void {
                        throw new MarkedError();
                    }

                    /** @throws (MarkerA|MarkerB)&Throwable */
                    public function written(): void {
                        throw new MarkedError();
                    }
                }'),
        );
    }

    public function testRelativeClassInAnyCaseAndClassWithParenthesesAsThrows(): void
    {
        $this->assertSame(
            [],
            $this->analyzeThrows('<?php
                namespace Ns;

                class ParentError extends \Exception {}

                class Error extends ParentError {
                    /** @throws Self */
                    public static function a(): void {
                        throw new self();
                    }

                    /** @throws STATIC */
                    public static function b(): void {
                        throw new self();
                    }

                    /** @throws Parent */
                    public static function c(): void {
                        throw new ParentError();
                    }
                }

                /** @throws Error() */
                function d(): void {
                    throw new Error();
                }

                /** @throws (Error */
                function e(): void {
                    throw new Error();
                }

                /** @throws ParentError)|Error */
                function f(): void {
                    throw new Error();
                }'),
        );
    }

    public function testNullAloneAsThrowsIsReported(): void
    {
        $this->assertSame(
            ['ReservedWord 2: null is a reserved word'],
            $this->analyzeThrows('<?php
                /** @throws null */
                function foo(): void {}'),
        );
    }

    public function testHttpCodeAsThrowsIsReported(): void
    {
        $this->assertSame(
            ['InvalidDocblock 3: @throws expects a class, 404 given, in docblock for show'],
            $this->analyzeThrows('<?php
                /**
                 * @throws 404 Not Found
                 */
                function show(): void {}'),
        );
    }

    public function testHttpCodeAsThrowsInANamespaceIsReported(): void
    {
        $this->assertSame(
            ['InvalidDocblock 6: @throws expects a class, 404 given, in docblock for Foo\A::show'],
            $this->analyzeThrows('<?php
                namespace Foo;

                final class A {
                    /**
                     * @throws 404 Not Found
                     */
                    public function show(): void {}
                }'),
        );
    }

    public function testNumbersAsThrowsAreReported(): void
    {
        $this->assertSame(
            [
                'InvalidDocblock 2: @throws expects a class, 500 given, in docblock for union',
                'InvalidDocblock 5: @throws expects a class, 500 given, in docblock for intersection',
                'InvalidDocblock 8: @throws expects a class, -1 given, in docblock for negative',
                'InvalidDocblock 11: @throws expects a class, 404 given, in docblock for fullyQualified',
            ],
            $this->analyzeThrows('<?php
                /** @throws RuntimeException|500 */
                function union(): void {}

                /** @throws RuntimeException&500 */
                function intersection(): void {}

                /** @throws -1 */
                function negative(): void {}

                /** @throws \404 */
                function fullyQualified(): void {}'),
        );
    }

    public function testHttpCodeAsThrowsKeepsTheOtherTags(): void
    {
        $this->assertSame(
            [
                'InvalidDocblock 3: @throws expects a class, 404 given, in docblock for foo',
                'MissingThrowsDocblock 11: LogicException is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
            ],
            $this->analyzeThrows('<?php
                /**
                 * @throws 404 Not Found
                 * @throws LogicException
                 */
                function foo(): void {
                    throw new LogicException();
                }

                function bar(): void {
                    foo();
                }'),
        );
    }

    public function testNumberInTheDescriptionOfThrowsIsNotReported(): void
    {
        $this->assertSame(
            [],
            $this->analyzeThrows('<?php
                /** @throws RuntimeException 404 Not Found */
                function foo(): void {
                    throw new RuntimeException();
                }'),
        );
    }

    public function testNullableAsThrowsIsTheClass(): void
    {
        $this->assertSame(
            [
                'MissingThrowsDocblock 13: LogicException is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
            ],
            $this->analyzeThrows('<?php
                /** @throws ?LogicException */
                function nullable(): void {
                    throw new LogicException();
                }

                /** @throws LogicException|null */
                function orNull(): void {
                    throw new LogicException();
                }

                function declaresNothing(): void {
                    nullable();
                }'),
        );
    }

    public function testIntersectionWithAnAliasAsThrows(): void
    {
        $this->assertSame(
            [],
            $this->analyzeThrows('<?php
                interface Marker {}
                class NewError extends Exception {}
                class Both extends NewError implements Marker {}
                class_alias(NewError::class, OldError::class);

                /** @throws OldError&Marker */
                function callee(): void {
                    throw new Both();
                }
                function catchesTheClass(): void {
                    try { callee(); } catch (NewError $_) {}
                }'),
        );
    }

    public function testTemplateBoundByAnAliasAsThrows(): void
    {
        $this->assertSame(
            [
                'MissingThrowsDocblock 17: ChildError is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
            ],
            $this->analyzeThrows('<?php
                class NewError extends Exception {}
                class ChildError extends NewError {}
                class_alias(NewError::class, OldError::class);

                /**
                 * @template E of OldError
                 * @param E $e
                 * @throws E
                 */
                function rethrow(OldError $e): void {
                    throw $e;
                }

                function caller(): void {
                    // the class the template is bound to
                    rethrow(new ChildError());
                }'),
        );
    }

    public function testIgnoredExceptionNamedByItsAlias(): void
    {
        $config = Config::getInstance();
        $config->ignored_exceptions['OldError'] = true;
        $config->ignored_exceptions_and_descendants['OldParentError'] = true;

        $this->assertSame(
            [],
            $this->analyzeThrows('<?php
                class NewError extends Exception {}
                class_alias(NewError::class, OldError::class);
                class NewParentError extends Exception {}
                class_alias(NewParentError::class, OldParentError::class);

                /** @throws OldError */
                function callee(): void {
                    throw new NewError();
                }
                function throwsIgnored(): void {
                    callee();
                    throw new NewError();
                }
                function throwsIgnoredParent(): void {
                    throw new NewParentError();
                }'),
        );
    }

    public function testIgnoredExceptionInterfaceAndItsDescendants(): void
    {
        $config = Config::getInstance();
        $config->ignored_exceptions_and_descendants['Ignored'] = true;

        $this->assertSame(
            ['MissingThrowsDocblock 22: Other is thrown but not caught - please either catch'
                . ' or add a @throws annotation'],
            $this->analyzeThrows('<?php
                interface Ignored extends Throwable {}
                interface ChildOfIgnored extends Ignored {}
                class Implementing extends Exception implements Ignored {}
                class ImplementingAChild extends Exception implements ChildOfIgnored {}
                class Descendant extends Implementing {}
                class Other extends Exception {}

                function f(int $i, ChildOfIgnored $e): void {
                    if ($i === 1) {
                        throw new Implementing();
                    }
                    if ($i === 2) {
                        throw new ImplementingAChild();
                    }
                    if ($i === 3) {
                        throw new Descendant();
                    }
                    if ($i === 4) {
                        throw $e;
                    }
                    throw new Other();
                }'),
        );
    }

    public function testClassWithAnUnknownParentAsThrows(): void
    {
        $this->testConfig->setCustomErrorLevel('UndefinedClass', Config::REPORT_SUPPRESS);
        $this->testConfig->setCustomErrorLevel('MissingDependency', Config::REPORT_SUPPRESS);

        $this->assertSame(
            [
                'InvalidThrow 13: Class supplied for @throws NotThrowable does not implement Throwable',
                'InvalidThrow 20: Class supplied for @throws NotThrowable&Failure does not implement Throwable',
            ],
            $this->analyzeThrows('<?php
                class EngineException extends Vendor\BuildException {}

                class NotThrowable implements Vendor\Failure {}

                /** @throws EngineException */
                function build(): void {}

                /** @throws EngineException&Countable */
                function buildAll(): void {}

                /**
                 * @throws NotThrowable
                 */
                function run(): void {}

                /** @throws Marker&Vendor\Gone */
                function runUnknown(): void {}

                /** @throws NotThrowable&Failure */
                function runAll(): void {}

                interface Failure extends Vendor\Failure {}

                interface Marker {}'),
        );
    }

    public function testIntersectionWithSelfInATraitAsThrows(): void
    {
        $this->assertSame(
            ['InvalidThrow 3: Class supplied for @throws NotThrowable&Countable does not implement Throwable'],
            $this->analyzeThrows('<?php
                trait CreatesItself {
                    /** @throws self&Countable */
                    public function create(): void {}
                }

                class NotThrowable {
                    use CreatesItself;
                }'),
        );
    }

    /**
     * The inherited `self` is the class of the method it is written on
     */
    public function testInheritedSelfAsThrows(): void
    {
        $this->assertSame(
            [],
            $this->analyzeThrows('<?php
                class Base extends Exception {
                    /** @throws self */
                    public function a(): void {
                        throw new self();
                    }
                }

                class Child extends Base {
                    public function a(): void {
                        throw new Base();
                    }
                }'),
        );
    }

    public function testIntersectionWithThrowableAsThrows(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                interface A {}

                interface C {
                    /**
                     * @throws A&\Throwable
                     */
                    public function c(): void;

                    /**
                     * @throws A&\Throwable|RuntimeException
                     */
                    public function d(): void;
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
        $this->assertSame(0, IssueBuffer::getErrorCount());
    }

    public function testIntersectionWithoutThrowableAsThrows(): void
    {
        $this->expectExceptionMessage('InvalidThrow');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                interface A {}
                interface B {}

                interface C {
                    /**
                     * @throws A&B
                     */
                    public function c(): void;
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testInvalidIntersectionIsReportedOnceNamingTheGroup(): void
    {
        $this->expectExceptionMessage('Class supplied for @throws A&B does not implement Throwable');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                interface A {}
                interface B {}

                interface C {
                    /**
                     * @throws A&B
                     */
                    public function c(): void;
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testClassDeclaredOnItsOwnBesideAnIntersectionOfItIsStillChecked(): void
    {
        $this->expectExceptionMessage('Class supplied for @throws NotAnException does not implement Throwable');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                interface NotAnException {}

                /**
                 * @throws NotAnException
                 * @throws NotAnException&\\Throwable
                 */
                function f(): void {}',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testClassDeclaredOnItsOwnInAUnionWithAnIntersectionOfItIsStillChecked(): void
    {
        $this->expectExceptionMessage('Class supplied for @throws NotAnException does not implement Throwable');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                interface NotAnException {}

                /**
                 * @throws NotAnException|(NotAnException&\\Throwable)
                 */
                function f(): void {}',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testParenthesesAroundAnIntersectionAsThrows(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                interface A {}

                interface C {
                    /**
                     * @throws (A&\Throwable)|\RuntimeException
                     */
                    public function c(): void;
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
        $this->assertSame(0, IssueBuffer::getErrorCount());
    }

    public function testOneInvalidIntersectionAmongSeveralAsThrows(): void
    {
        $this->expectExceptionMessage('InvalidThrow');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                interface A {}
                interface B {}

                interface C {
                    /**
                     * @throws A&B|A&\Throwable|B&\Throwable
                     */
                    public function c(): void;
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testThrowOfASwitchCaseThatNeverReachesItsEnd(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MissingThrowsDocblock');
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                function f(int $i): void {
                    switch ($i) {
                        case 1:
                            throw new LogicException();
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testThrowOfAConditionInAGroupOfSwitchTrueCases(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MissingThrowsDocblock');
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @throws RuntimeException */
                function a(int $i): bool {
                    return $i > 1 ? true : throw new RuntimeException();
                }

                function f(int $i): int {
                    switch (true) {
                        case $i === 3:
                        case a($i):
                        case $i === 4:
                            return 1;
                        default:
                            return 2;
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testThrowOfAnImpossibleDefaultIsNotReported(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @param "a"|"b" $s */
                function f(string $s): int {
                    switch ($s) {
                        case "a":
                            return 1;
                        case "b":
                            return 2;
                        default:
                            throw new LogicException();
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCatchingTheThrowableOfAnIntersectionCoversTheGroup(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                interface Marker {}
                final class MarkedException extends RuntimeException implements Marker {}
                class Svc {
                    /** @throws Marker&\Throwable */
                    public function run(): void {
                        throw new MarkedException();
                    }
                }
                function caller(Svc $s): void {
                    try {
                        $s->run();
                    } catch (\Throwable) {
                    }
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
        $this->assertSame(0, IssueBuffer::getErrorCount());
    }

    public function testDeclaringTheThrowableOfAnIntersectionCoversTheGroup(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                interface Marker {}
                final class MarkedException extends RuntimeException implements Marker {}
                class Svc {
                    /** @throws Marker&\Throwable */
                    public function run(): void {
                        throw new MarkedException();
                    }
                }
                /** @throws Throwable */
                function caller(Svc $s): void {
                    $s->run();
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
        $this->assertSame(0, IssueBuffer::getErrorCount());
    }

    public function testNotHandlingAnIntersectionInTheCallerIsReported(): void
    {
        $this->expectExceptionMessage('Throwable is thrown but not caught');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                interface Marker {}
                final class MarkedException extends RuntimeException implements Marker {}
                class Svc {
                    /** @throws Marker&\Throwable */
                    public function run(): void {
                        throw new MarkedException();
                    }
                }
                function caller(Svc $s): void {
                    $s->run();
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testInheritedIntersectionThrowsCoversTheGroupInTheCaller(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                interface Marker {}
                final class MarkedException extends RuntimeException implements Marker {}
                class Svc {
                    /** @throws Marker&\Throwable */
                    public function run(): void {
                        throw new MarkedException();
                    }
                }
                class Child extends Svc {
                    public function run(): void {
                        throw new MarkedException();
                    }
                }
                function caller(Child $s): void {
                    try {
                        $s->run();
                    } catch (\Throwable) {
                    }
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
        $this->assertSame(0, IssueBuffer::getErrorCount());
    }

    public function testInheritedThrowableClassAsThrows(): void
    {
        $this->addFile(
            'somefile.php',
            '<?php
                class MyException extends Exception {}

                class Foo {
                    /**
                     * @throws MyException|Throwable
                     * @psalm-mutation-free
                     */
                    public function bar() : void {}
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testGenericThrowableClassAsThrows(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @template T */
                final class MyException extends Exception {
                    /** @param T $data */
                    public function __construct(public mixed $data) {}
                }

                /**
                 * @throws MyException<DateTime>
                 */
                function foo(): void {
                    throw new MyException(new DateTime());
                }

                /**
                 * @throws MyException<array<int, string>>|RuntimeException some description
                 */
                function bar(bool $b): void {
                    if ($b) {
                        throw new RuntimeException();
                    }
                    throw new MyException([1 => "a"]);
                }

                /**
                 * @throws MyException<array<int, string>>
                 */
                function baz(): void {
                    foo();
                }

                function qux(): void {
                    try {
                        bar(true);
                    } catch (MyException|RuntimeException) {}
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testUndefinedGenericClassAsThrows(): void
    {
        $this->expectExceptionMessage('UndefinedDocblockClass - somefile.php:3:28 - Docblock-defined class, interface or enum named Foo does not exist');
        $this->expectException(CodeException::class);

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @throws Foo<int, string>
                 */
                function bar() : void {}',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testUndocumentedThrowOfGenericClass(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @template T */
                final class MyException extends Exception {}

                /**
                 * @throws MyException<int>
                 */
                function foo(): void {
                    throw new RuntimeException();
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testUndocumentedCallInForeachLoop(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @throws Exception */
                function documented(): void {
                    if (rand(0, 1)) {
                        throw new Exception();
                    }
                }

                function foo(): void {
                        foreach ([1, 2] as $value) {
                            documented();
                        }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUndocumentedThrowInForeachLoop(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @throws Exception */
                function documented(): void {
                    if (rand(0, 1)) {
                        throw new Exception();
                    }
                }

                function foo(): void {
                        foreach ([1, 2] as $value) {
                            throw new Exception();
                        }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUndocumentedCallInForLoop(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @throws Exception */
                function documented(): void {
                    if (rand(0, 1)) {
                        throw new Exception();
                    }
                }

                function foo(): void {
                        for ($i = 0; $i < 3; $i++) {
                            documented();
                        }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUndocumentedCallInDoWhileCondition(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @throws Exception */
                function documented(): bool {
                    if (rand(0, 1)) {
                        throw new Exception();
                    }

                    return (bool) rand(0, 1);
                }

                function foo(): void {
                    do {
                        echo "";
                    } while (documented());
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUndocumentedCallInDoWhileConditionAfterAnAssigningBody(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @throws Exception */
                function documented(): bool {
                    if (rand(0, 1)) {
                        throw new Exception();
                    }

                    return (bool) rand(0, 1);
                }

                function foo(): void {
                    $i = 0;
                    do {
                        $i++;
                    } while (documented());
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUndocumentedThrowInForLoop(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @throws Exception */
                function documented(): void {
                    if (rand(0, 1)) {
                        throw new Exception();
                    }
                }

                function foo(): void {
                        for ($i = 0; $i < 3; $i++) {
                            throw new Exception();
                        }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUndocumentedCallInWhileLoop(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @throws Exception */
                function documented(): void {
                    if (rand(0, 1)) {
                        throw new Exception();
                    }
                }

                function foo(): void {
                        while (rand(0, 1)) {
                            documented();
                        }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testUndocumentedThrowInWhileLoop(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @throws Exception */
                function documented(): void {
                    if (rand(0, 1)) {
                        throw new Exception();
                    }
                }

                function foo(): void {
                        while (rand(0, 1)) {
                            throw new Exception();
                        }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCaughtThrowInLoopIsNotReported(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /** @throws Exception */
                function documented(): void {
                    if (rand(0, 1)) {
                        throw new Exception();
                    }
                }

                function foo(): void {
                    foreach ([1, 2] as $value) {
                        try {
                            documented();
                        } catch (Exception) {
                        }
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testExceptionOfAnOperandOfAnExpressionIsReported(): void
    {
        $this->assertSame(
            [
                'MissingThrowsDocblock 7: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
                'MissingThrowsDocblock 8: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
                'MissingThrowsDocblock 9: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
                'MissingThrowsDocblock 10: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
                'MissingThrowsDocblock 11: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
                'MissingThrowsDocblock 12: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
                'MissingThrowsDocblock 13: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
                'MissingThrowsDocblock 14: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
                'MissingThrowsDocblock 15: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
                'MissingThrowsDocblock 16: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
                'MissingThrowsDocblock 18: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
                'MissingThrowsDocblock 21: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
            ],
            $this->analyzeThrows('<?php
                class Failure extends Exception {}

                /** @throws Failure */
                function fails(): int { throw new Failure(); }

                function inTheElseOfATernary(bool $b): int { return $b ? 1 : fails(); }
                function inTheIfOfATernary(bool $b): int { return $b ? fails() : 1; }
                function thrownInATernary(bool $b): int { return $b ? 1 : throw new Failure(); }
                function inAShortTernary(int $i): int { return $i ?: fails(); }
                function inACoalesce(?int $i): int { return $i ?? fails(); }
                function inAMatchArm(int $i): int { return match ($i) { 1 => 1, default => fails() }; }
                function onTheLeftOfAnAnd(bool $b): bool { return fails() && $b; }
                function onTheRightOfAnAnd(bool $b): bool { return $b && fails(); }
                function onTheRightOfAnOr(bool $b): bool { return $b || fails(); }
                function onTheRightOfAnAndInAnIf(bool $b): int { if ($b && fails()) { return 1; } return 2; }
                function onTheRightOfAnAndInAnElseif(?int $i, bool $b): int {
                    if ($i === null) { return 0; } elseif ($b && fails()) { return 1; }
                    return 2;
                }
                function inANullsafeCall(?Thrower $t): ?int { return $t?->fails(); }

                final class Thrower {
                    /** @throws Failure */
                    public function fails(): int { throw new Failure(); }
                }

                function caughtAroundATernary(bool $b): int {
                    try { return $b ? 1 : fails(); } catch (Failure) { return 2; }
                }

                /** @throws Failure */
                function documentedInATernary(bool $b): int { return $b ? 1 : fails(); }'),
        );
    }

    public function testThrowOfTheDefaultOfAMatchIsReportedOnlyWhereAValueGetsToIt(): void
    {
        $this->assertSame(
            [
                'TypeDoesNotContainType 14: Type \'b\' for $s is always \'b\', so its negation can never be true',
                'MissingThrowsDocblock 20: LogicException is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
            ],
            $this->analyzeThrows(
                '<?php
                enum Suit { case Hearts; case Spades; }

                function everyCase(Suit $s): int {
                    return match ($s) {
                        Suit::Hearts => 1,
                        Suit::Spades => 2,
                        default => throw new LogicException(),
                    };
                }

                function everyLiteral(bool $b): int {
                    $s = $b ? "a" : "b";
                    return match ($s) { "a" => 1, "b" => 2, default => throw new LogicException() };
                }

                function aCaseLeft(Suit $s): int {
                    return match ($s) {
                        Suit::Hearts => 1,
                        default => throw new LogicException(),
                    };
                }',
                '8.1',
            ),
        );
    }

    public function testThrowInAFinallyIsReported(): void
    {
        $this->assertSame(
            [
                'MissingThrowsDocblock 6: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
                'MissingThrowsDocblock 13: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
            ],
            $this->analyzeThrows('<?php
                class Failure extends Exception {}

                function throwsInTheFinally(): void {
                    try { echo 1; } finally {
                        throw new Failure();
                    }
                }

                function callsInTheFinally(): void {
                    $a = 1;
                    try { echo $a; } finally {
                        documented();
                        $a = 2;
                    }
                }

                /** @throws Failure */
                function documented(): void {
                    try { echo 1; } finally {
                        if (rand(0, 1)) {
                            throw new Failure();
                        }
                    }
                }

                function caughtByTheTryAround(): void {
                    try {
                        try { echo 1; } finally {
                            documented();
                        }
                    } catch (Failure $_) {
                    }
                }'),
        );
    }

    public function testExceptionDiscardedByAFinallyThatAlwaysLeavesIsNotReported(): void
    {
        $this->assertSame(
            [
                'MissingThrowsDocblock 16: Failure is thrown but not caught - please either catch'
                    . ' or add a @throws annotation',
            ],
            $this->analyzeThrows('<?php
                class Failure extends Exception {}
                class Other extends Exception {}

                /** @throws Other */
                function replaced(): void {
                    try {
                        throw new Failure();
                    } finally {
                        throw new Other();
                    }
                }

                function sometimesReplaced(): void {
                    try {
                        throw new Failure();
                    } finally {
                        if (rand(0, 1)) {
                            exit;
                        }
                    }
                }'),
        );
    }

    public function testUndocumentedThrow(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @psalm-pure
                 */
                function foo(int $x, int $y) : int {
                    if ($y === 0) {
                        throw new \RangeException("Cannot divide by zero");
                    }

                    if ($y < 0) {
                        throw new \InvalidArgumentException("This is also bad");
                    }

                    return intdiv($x, $y);
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testDocumentedThrow(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @throws RangeException
                 * @throws InvalidArgumentException
                 * @psalm-pure
                 */
                function foo(int $x, int $y) : int {
                    if ($y === 0) {
                        throw new \RangeException("Cannot divide by zero");
                    }

                    if ($y < 0) {
                        throw new \InvalidArgumentException("This is also bad");
                    }

                    return intdiv($x, $y);
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testTemplateAsThrows(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @template E of Exception
                 * @param E $e
                 * @throws E
                 */
                function foo(Exception $e): void {
                    throw $e;
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testCallThatBindsTheThrownTemplateThrowsWhatItBindsItTo(): void
    {
        $not_caught = ' is thrown but not caught - please either catch or add a @throws annotation';

        self::assertSame(
            [
                'MissingThrowsDocblock 12: InvalidArgumentException' . $not_caught,
            ],
            $this->analyzeThrows('<?php
                /**
                 * @template E of Exception
                 * @param E $e
                 * @throws E
                 */
                function rethrow(Exception $e): void {
                    throw $e;
                }

                function undeclared(): void {
                    rethrow(new InvalidArgumentException());
                }

                /** @throws LogicException */
                function declared(): void {
                    rethrow(new InvalidArgumentException());
                }

                function caught(): void {
                    try {
                        rethrow(new InvalidArgumentException());
                    } catch (LogicException $_) {}
                }'),
        );
    }

    public function testCallThatCannotBindTheThrownTemplateThrowsItsBound(): void
    {
        $not_caught = ' is thrown but not caught - please either catch or add a @throws annotation';

        self::assertSame(
            [
                'MissingThrowsDocblock 13: Exception' . $not_caught,
            ],
            $this->analyzeThrows('<?php
                /**
                 * @template E of Exception
                 * @param E $e
                 * @throws E
                 */
                function rethrow(Exception $e): void {
                    throw $e;
                }

                /** @param list<Exception> $es */
                function unknown(array $es): void {
                    rethrow($es[0]);
                }'),
        );
    }

    public function testCallThatBindsTheThrownTemplateToATemplateOfTheCallerThrowsItAsThatTemplate(): void
    {
        $not_caught = ' is thrown but not caught - please either catch or add a @throws annotation';

        self::assertSame(
            [
                'MissingThrowsDocblock 25: RuntimeException' . $not_caught,
            ],
            $this->analyzeThrows('<?php
                /**
                 * @template E of Exception
                 * @param E $e
                 * @throws E
                 */
                function rethrow(Exception $e): void {
                    throw $e;
                }

                /**
                 * @template E2 of RuntimeException
                 * @param E2 $e
                 * @throws E2
                 */
                function forward(RuntimeException $e): void {
                    rethrow($e);
                }

                /**
                 * @template E3 of RuntimeException
                 * @param E3 $e
                 */
                function undeclaredForward(RuntimeException $e): void {
                    rethrow($e);
                }'),
        );
    }

    public function testThrowOfATemplateNotDeclaredAsThrownReportsItsBound(): void
    {
        $not_caught = ' is thrown but not caught - please either catch or add a @throws annotation';

        self::assertSame(
            [
                'MissingThrowsDocblock 8: RuntimeException' . $not_caught,
            ],
            $this->analyzeThrows('<?php

                /**
                 * @template E3 of RuntimeException
                 * @param E3 $e
                 */
                function undeclaredThrowOfATemplate(RuntimeException $e): void {
                    throw $e;
                }'),
        );
    }

    public function testMethodsThatThrowATemplateOfTheirClassOrTheirOwn(): void
    {
        self::assertSame(
            [],
            $this->analyzeThrows('<?php

                /**
                 * @template T of Exception
                 */
                final class Thrower {
                    /** @param T $e */
                    public function __construct(private Exception $e) {}

                    /** @throws T */
                    public function throwIt(): void {
                        throw $this->e;
                    }

                    /**
                     * @template E4 of Exception
                     * @param E4 $e
                     * @throws E4
                     */
                    public static function throwStatic(Exception $e): void {
                        throw $e;
                    }
                }

                /** @throws LogicException */
                function throwers(): void {
                    (new Thrower(new InvalidArgumentException()))->throwIt();
                    Thrower::throwStatic(new DomainException());
                }'),
        );
    }

    public function testTemplateDeclaredBesideAClassIsThrownAsBoth(): void
    {
        $not_caught = ' is thrown but not caught - please either catch or add a @throws annotation';

        self::assertSame(
            [
                'MissingThrowsDocblock 14: LogicException' . $not_caught,
            ],
            $this->analyzeThrows('<?php

                /**
                 * @template E5 of Exception
                 * @param E5 $e
                 * @throws E5|LogicException
                 */
                function withAClass(Exception $e): void {
                    throw $e;
                }

                /** @throws InvalidArgumentException */
                function partlyDeclared(): void {
                    withAClass(new InvalidArgumentException());
                }'),
        );
    }

    public function testConstructorThatThrowsATemplateOfItsClass(): void
    {
        $not_caught = ' is thrown but not caught - please either catch or add a @throws annotation';

        self::assertSame(
            [
                'MissingThrowsDocblock 17: InvalidArgumentException' . $not_caught,
            ],
            $this->analyzeThrows('<?php

                /**
                 * @template E6 of Exception
                 */
                final class ThrowingConstructor {
                    /**
                     * @param E6 $e
                     * @throws E6
                     */
                    public function __construct(Exception $e) {
                        throw $e;
                    }
                }

                function constructed(): void {
                    new ThrowingConstructor(new InvalidArgumentException());
                }'),
        );
    }

    public function testThrowOfAnotherClassOfTheBoundIsNotCoveredByTheTemplate(): void
    {
        $not_caught = ' is thrown but not caught - please either catch or add a @throws annotation';

        self::assertSame(
            [
                'MissingThrowsDocblock 10: RuntimeException' . $not_caught,
            ],
            $this->analyzeThrows('<?php

                /**
                 * @template E of Exception
                 * @param E $e
                 * @throws E
                 */
                function rethrowOrOther(Exception $e, bool $b): void {
                    if ($b) {
                        throw new RuntimeException();
                    }
                    throw $e;
                }'),
        );
    }

    public function testBodyOfAnImplementationOfAThrownTemplateIsCheckedAgainstIt(): void
    {
        $not_caught = ' is thrown but not caught - please either catch or add a @throws annotation';

        self::assertSame(
            [
                'MissingThrowsDocblock 14: RuntimeException' . $not_caught,
            ],
            $this->analyzeThrows('<?php

                interface RethrowerI {
                    /**
                     * @template E of Exception
                     * @param E $e
                     * @throws E
                     */
                    public function rethrow(Exception $e): void;
                }

                final class Rethrower implements RethrowerI {
                    public function rethrow(Exception $e): void {
                        throw new RuntimeException();
                    }
                }'),
        );
    }

    public function testBodyOfAMethodOfAClassBoundByExtendsMayThrowTheBoundClass(): void
    {
        $not_caught = ' is thrown but not caught - please either catch or add a @throws annotation';

        self::assertSame(
            [
                'MissingThrowsDocblock 16: RuntimeException' . $not_caught,
                'MissingThrowsDocblock 23: RuntimeException' . $not_caught,
            ],
            $this->analyzeThrows('<?php

                /** @template T of Exception */
                abstract class BaseThrower {
                    /** @throws T */
                    abstract public function throwIt(): void;
                }

                /** @extends BaseThrower<InvalidArgumentException> */
                final class BoundThrower extends BaseThrower {
                    public function throwIt(): void {
                        throw new InvalidArgumentException();
                    }

                    public function other(): void {
                        throw new RuntimeException();
                    }
                }

                /** @extends BaseThrower<InvalidArgumentException> */
                final class ChildThrower extends BaseThrower {
                    public function throwIt(): void {
                        throw new RuntimeException();
                    }
                }'),
        );
    }

    public function testBodyOfAMethodOfAClassBoundToATemplateMayThrowIt(): void
    {
        self::assertSame(
            [],
            $this->analyzeThrows('<?php

                /** @template T of Exception */
                abstract class BaseThrower {
                    /** @throws T */
                    abstract public function throwIt(): void;
                }

                /**
                 * @template U of Exception
                 * @extends BaseThrower<U>
                 */
                abstract class GenericThrower extends BaseThrower {
                    /** @param U $e */
                    public function __construct(private Exception $e) {}

                    public function throwIt(): void {
                        throw $this->e;
                    }
                }'),
        );
    }

    public function testAnotherClassThrownAtTheLocationOfATemplateIsNotCoveredByIt(): void
    {
        $not_caught = ' is thrown but not caught - please either catch or add a @throws annotation';

        self::assertSame(
            [
                'MissingThrowsDocblock 9: RuntimeException' . $not_caught,
            ],
            $this->analyzeThrows('<?php

                /**
                 * @template E of Exception
                 * @param E $e
                 * @throws E
                 */
                function sameLocation(Exception $e, bool $b): void {
                    throw $b ? $e : new RuntimeException();
                }'),
        );
    }

    public function testCallThrowingAnotherClassOfTheCalleeAtTheLocationOfTheTemplateIsNotCovered(): void
    {
        $not_caught = ' is thrown but not caught - please either catch or add a @throws annotation';

        self::assertSame(
            [
                'MissingThrowsDocblock 18: RuntimeException' . $not_caught,
            ],
            $this->analyzeThrows('<?php

                /**
                 * @template E of Exception
                 * @param E $e
                 * @throws E|RuntimeException
                 */
                function withRuntime(Exception $e): void {
                    throw $e;
                }

                /**
                 * @template E of Exception
                 * @param E $e
                 * @throws E
                 */
                function forwardsWithRuntime(Exception $e): void {
                    withRuntime($e);
                }'),
        );
    }

    public function testCallThrowingAnotherClassOfTheBoundIsNotCoveredByTheTemplate(): void
    {
        $not_caught = ' is thrown but not caught - please either catch or add a @throws annotation';

        self::assertSame(
            [
                'MissingThrowsDocblock 15: RuntimeException' . $not_caught,
            ],
            $this->analyzeThrows('<?php

                /** @throws RuntimeException */
                function fails(): void {
                    throw new RuntimeException();
                }

                /**
                 * @template E of Exception
                 * @param E $e
                 * @throws E
                 */
                function rethrowOrCall(Exception $e, bool $b): void {
                    if ($b) {
                        fails();
                    }
                    throw $e;
                }'),
        );
    }

    public function testCallBindsTheThrownTemplateOfAnImplementationWithoutADocblock(): void
    {
        self::assertSame(
            [],
            $this->analyzeThrows('<?php

                interface RethrowerI {
                    /**
                     * @template E of Exception
                     * @param E $e
                     * @throws E
                     */
                    public function rethrow(Exception $e): void;
                }

                final class Rethrower implements RethrowerI {
                    public function rethrow(Exception $e): void {
                        throw $e;
                    }
                }

                /** @throws LogicException */
                function f(Rethrower $r): void {
                    $r->rethrow(new InvalidArgumentException());
                }'),
        );
    }

    public function testCallBindsTheThrownClassTemplateOfAnInheritedMethod(): void
    {
        self::assertSame(
            [],
            $this->analyzeThrows('<?php

                /** @template T of Exception */
                abstract class BaseThrower {
                    /** @throws T */
                    abstract public function throwIt(): void;
                }

                /** @extends BaseThrower<InvalidArgumentException> */
                final class ChildThrower extends BaseThrower {
                    public function throwIt(): void {
                        throw new InvalidArgumentException();
                    }
                }

                /** @throws LogicException */
                function g(ChildThrower $t): void {
                    $t->throwIt();
                }'),
        );
    }

    /**
     * @return list<string>
     */
    private function analyzeThrows(string $code, string $php_version = '8.0'): array
    {
        Config::getInstance()->check_for_throws_docblock = true;
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion($php_version, 'tests');

        $this->addFile('somefile.php', $code);
        $this->analyzeFile('somefile.php', new Context());

        return array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ': ' . $issue->message,
            array_values(array_filter(
                IssueBuffer::getIssuesDataForFile('somefile.php'),
                static fn(IssueData $issue): bool => $issue->type !== 'MissingOverrideAttribute',
            )),
        );
    }

    public function testDocumentedThrowUnionWithSpacesAroundPipe(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @throws RangeException | InvalidArgumentException
                 * @psalm-pure
                 */
                function foo(int $x, int $y) : int {
                    if ($y === 0) {
                        throw new \RangeException("Cannot divide by zero");
                    }

                    if ($y < 0) {
                        throw new \InvalidArgumentException("This is also bad");
                    }

                    return intdiv($x, $y);
                }

                /**
                 * @throws RangeException
                 *     |InvalidArgumentException
                 * @psalm-pure
                 */
                function bar(int $x, int $y) : int {
                    if ($y === 0) {
                        throw new \RangeException("Cannot divide by zero");
                    }

                    if ($y < 0) {
                        throw new \InvalidArgumentException("This is also bad");
                    }

                    return intdiv($x, $y);
                }

                /**
                 * @throws RangeException |InvalidArgumentException when $y is not positive
                 * @psalm-pure
                 */
                function baz(int $x, int $y) : int {
                    if ($y === 0) {
                        throw new \RangeException("Cannot divide by zero");
                    }

                    if ($y < 0) {
                        throw new \InvalidArgumentException("This is also bad");
                    }

                    return intdiv($x, $y);
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testThrowsTypeFollowedByDescription(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                final class T1 {
                    public static function t1(): void {}
                }

                /**
                 * @throws RangeException {@see T1::t1()}
                 */
                function foo(): void {
                    throw new \RangeException();
                }

                /**
                 * @throws RangeException : when the moon is full
                 */
                function bar(): void {
                    throw new \RangeException();
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testDocumentedParentThrow(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @throws Exception
                 * @psalm-pure
                 */
                function foo(int $x, int $y) : int {
                    if ($y === 0) {
                        throw new \RangeException("Cannot divide by zero");
                    }

                    if ($y < 0) {
                        throw new \InvalidArgumentException("This is also bad");
                    }

                    return intdiv($x, $y);
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testThrowableInherited(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @throws Throwable
                 * @psalm-pure
                 */
                function foo(int $x, int $y) : int {
                    if ($y < 0) {
                        throw new \InvalidArgumentException("This is also bad");
                    }

                    return intdiv($x, $y);
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testUndocumentedThrowInFunctionCall(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @throws RangeException
                 * @throws InvalidArgumentException
                 * @psalm-pure
                 */
                function foo(int $x, int $y) : int {
                    if ($y === 0) {
                        throw new \RangeException("Cannot divide by zero");
                    }

                    if ($y < 0) {
                        throw new \InvalidArgumentException("This is also bad");
                    }

                    return intdiv($x, $y);
                }

                function bar(int $x, int $y) : void {
                    foo($x, $y);
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testDocumentedThrowInFunctionCallWithThrow(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @throws RangeException
                 * @throws InvalidArgumentException
                 * @psalm-pure
                 */
                function foo(int $x, int $y) : int {
                    if ($y === 0) {
                        throw new \RangeException("Cannot divide by zero");
                    }

                    if ($y < 0) {
                        throw new \InvalidArgumentException("This is also bad");
                    }

                    return intdiv($x, $y);
                }

                /**
                 * @throws RangeException
                 * @throws InvalidArgumentException
                 * @psalm-pure
                 */
                function bar(int $x, int $y) : void {
                    foo($x, $y);
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testDocumentedThrowInFunctionCallWithoutThrow(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                class Foo
                {
                    /**
                     * @throws \TypeError
                     * @psalm-pure
                     */
                    public static function notReallyThrowing(int $a): string
                    {
                        if ($a > 0) {
                            return "";
                        }

                        return (string) $a;
                    }

                    public function test(): string
                    {
                        try {
                            return self::notReallyThrowing(2);
                        } catch (\Throwable $E) {
                            return "";
                        }
                    }
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testCaughtThrowInFunctionCall(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @throws RangeException
                 * @throws InvalidArgumentException
                 * @psalm-pure
                 */
                function foo(int $x, int $y) : int {
                    if ($y === 0) {
                        throw new \RangeException("Cannot divide by zero");
                    }

                    if ($y < 0) {
                        throw new \InvalidArgumentException("This is also bad");
                    }

                    return intdiv($x, $y);
                }

                function bar(int $x, int $y) : void {
                    try {
                        foo($x, $y);
                    } catch (RangeException $e) {

                    } catch (InvalidArgumentException $e) {}
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testUncaughtThrowInFunctionCall(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @throws RangeException
                 * @throws InvalidArgumentException
                 * @psalm-pure
                 */
                function foo(int $x, int $y) : int {
                    if ($y === 0) {
                        throw new \RangeException("Cannot divide by zero");
                    }

                    if ($y < 0) {
                        throw new \InvalidArgumentException("This is also bad");
                    }

                    return intdiv($x, $y);
                }

                function bar(int $x, int $y) : void {
                    try {
                        foo($x, $y);
                    } catch (\RangeException $e) {

                    }
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testEmptyThrows(): void
    {
        $this->expectExceptionMessage('MissingDocblockType');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @throws
                 * @psalm-mutation-free
                 */
                function foo(int $x, int $y) : int {}',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testCaughtAllThrowInFunctionCall(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @throws RangeException
                 * @throws InvalidArgumentException
                 * @psalm-pure
                 */
                function foo(int $x, int $y) : int {
                    if ($y === 0) {
                        throw new \RangeException("Cannot divide by zero");
                    }

                    if ($y < 0) {
                        throw new \InvalidArgumentException("This is also bad");
                    }

                    return intdiv($x, $y);
                }

                function bar(int $x, int $y) : void {
                    try {
                        foo($x, $y);
                    } catch (Exception $e) {}
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testDocumentedThrowInInterfaceWithInheritDocblock(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                interface Foo
                {
                    /**
                     * @throws \InvalidArgumentException
                     * @psalm-mutation-free
                     */
                    public function test(): void;
                }

                class Bar implements Foo
                {
                    /**
                     * {@inheritdoc}
                     * @psalm-mutation-free
                     */
                    public function test(): void
                    {
                        throw new \InvalidArgumentException();
                    }
                }
                ',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testDocumentedThrowInInterfaceWithoutInheritDocblock(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                interface Foo
                {
                    /**
                     * @throws \InvalidArgumentException
                     * @psalm-mutation-free
                     */
                    public function test(): void;
                }

                class Bar implements Foo
                {
                    /**
                     * @psalm-mutation-free
                     */
                    public function test(): void
                    {
                        throw new \InvalidArgumentException();
                    }
                }
                ',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testThrowsOfTheParentClassWinOverThoseOfAnInterfaceWhateverTheReturnType(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                interface Runner
                {
                    /** @throws DomainException */
                    public function run(): void;

                    /** @throws DomainException */
                    public function count(): int;
                }

                class Base
                {
                    /** @throws RangeException */
                    public function run(): void
                    {
                        throw new RangeException();
                    }

                    /** @throws RangeException */
                    public function count(): int
                    {
                        throw new RangeException();
                    }
                }

                class Child extends Base implements Runner
                {
                    public function run(): void
                    {
                        throw new RangeException();
                    }

                    public function count(): int
                    {
                        throw new RangeException();
                    }
                }
                ',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testThrowsOfAnInterfaceAreNotThoseOfAMethodInheritingThemFromItsParentClass(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('MissingThrowsDocblock - somefile.php:17:');
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                interface Runner
                {
                    /** @throws DomainException */
                    public function count(): int;
                }

                class Base
                {
                    /** @throws RangeException */
                    public function count(): int { return 1; }
                }

                class Child extends Base implements Runner
                {
                    public function count(): int {
                        throw new DomainException();
                    }
                }',
        );

        $this->analyzeFile('somefile.php', new Context());
    }

    public function testDocumentedThrowInSubclassWithExtendedInheritDocblock(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                interface Foo
                {
                    /**
                     * @throws \InvalidArgumentException
                     * @psalm-mutation-free
                     */
                    public function test(): void;
                }

                class Bar implements Foo
                {
                    /**
                     * {@inheritdoc}
                     * @throws \OutOfBoundsException
                     * @psalm-mutation-free
                     */
                    public function test(): void
                    {
                        throw new \OutOfBoundsException();
                    }
                }
                ',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testDocumentedThrowInInterfaceWithExtendedInheritDocblock(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                interface Foo
                {
                    /**
                     * @throws \InvalidArgumentException
                     * @psalm-mutation-free
                     */
                    public function test(): void;
                }

                class Bar implements Foo
                {
                    /**
                     * {@inheritdoc}
                     * @throws \OutOfBoundsException
                     * @psalm-mutation-free
                     */
                    public function test(): void
                    {
                        throw new \InvalidArgumentException();
                    }
                }
                ',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testDocumentedThrowInInterfaceWithOverriddenDocblock(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                interface Foo
                {
                    /**
                     * @throws \InvalidArgumentException
                     * @psalm-mutation-free
                     */
                    public function test(): void;
                }

                class Bar implements Foo
                {
                    /**
                     * @throws \OutOfBoundsException
                     * @psalm-mutation-free
                     */
                    public function test(): void
                    {
                        throw new \InvalidArgumentException();
                    }
                }
                ',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testDocumentedThrowInsideCatch(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @return void
                 * @psalm-mutation-free
                 */
                function foo() : void {
                    try {
                        throw new Exception("foo");
                    } catch (Exception $e) {
                        throw new RuntimeException("bar");
                    }
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testNextCatchShouldIgnoreExceptionsCaughtByPreviousCatch(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @throws \RuntimeException
                 * @psalm-mutation-free
                 */
                function method(): void
                {
                    try {
                        throw new \LogicException();
                    } catch (\LogicException $e) {
                        throw new \RuntimeException();
                    } catch (\Exception $e) {
                        throw new \RuntimeException();
                    }
                }',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testUnknownExceptionInThrowsOfACalledMethod(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                final class Monkey {
                    /** @throws InvalidArgumentException
                     * @psalm-mutation-free */
                    public function spendsItsDay(): void {
                        $this->havingFun();
                    }
                    /** @throws \Monkey\Shit
                     * @psalm-mutation-free */
                    private function havingFun(): void {}
                }
            ',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    public function testDocumentedThrowInterfaceWithFunctionCallWithImplementedExceptionThrow(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                interface TestExceptionInterface extends Throwable
                {
                }

                class TestException extends Exception implements TestExceptionInterface
                {
                }

                class Example
                {
                    /**
                     * @throws Throwable
                     * @psalm-mutation-free
                     */
                    private function methodOne(): void {
                        $this->methodTwo();
                    }

                    /**
                     * @throws TestExceptionInterface
                     * @psalm-mutation-free
                     */
                    private function methodTwo(): void {
                        throw new TestException();
                    }
                }
            ',
        );

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }

    /**
     * @see https://github.com/vimeo/psalm/issues/11842
     *
     * `@method` has no `@throws` slot, so the fixture cannot declare the exception itself.
     * analyzeWithPluginInjectedThrows() adds it to the pseudo-method's MethodStorage::$throws
     * after scanning, the way a plugin that synthesises methods does. Caller::trigger() does not
     * document RuntimeException, so MissingThrowsDocblock is expected, exactly as for a real method.
     */
    public function testPseudoMethodThrowsPropagatedViaMagicCall(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method void doIt()
                 */
                class Foo {
                    public function __call(string $name, array $args): void {}
                }

                class Caller {
                    public function trigger(): void {
                        (new Foo())->doIt(); // throws RuntimeException, injected into the storage below
                    }
                }',
        );

        $this->analyzeWithPluginInjectedThrows('somefile.php', 'foo', 'doit', false, RuntimeException::class);
    }

    /**
     * @see https://github.com/vimeo/psalm/issues/11842
     */
    public function testPseudoMethodThrowsPropagatedWithoutMagicCall(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method void doIt()
                 */
                class Foo {}

                class Caller {
                    public function trigger(): void {
                        (new Foo())->doIt(); // throws RuntimeException, injected into the storage below
                    }
                }',
        );

        $this->analyzeWithPluginInjectedThrows('somefile.php', 'foo', 'doit', false, RuntimeException::class);
    }

    /**
     * @see https://github.com/vimeo/psalm/issues/11842
     */
    public function testPseudoStaticMethodThrowsPropagatedViaMagicCallStatic(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method static void doIt()
                 */
                class Foo {
                    public static function __callStatic(string $name, array $args): void {}
                }

                class Caller {
                    public function trigger(): void {
                        Foo::doIt(); // throws RuntimeException, injected into the storage below
                    }
                }',
        );

        $this->analyzeWithPluginInjectedThrows('somefile.php', 'foo', 'doit', true, RuntimeException::class);
    }

    /**
     * @see https://github.com/vimeo/psalm/issues/11842
     */
    public function testPseudoStaticMethodThrowsPropagatedWithoutMagicCallStatic(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method static void doIt()
                 */
                class Foo {}

                class Caller {
                    public function trigger(): void {
                        Foo::doIt(); // throws RuntimeException, injected into the storage below
                    }
                }',
        );

        $this->analyzeWithPluginInjectedThrows('somefile.php', 'foo', 'doit', true, RuntimeException::class);
    }

    /**
     * @see https://github.com/vimeo/psalm/issues/11842
     */
    public function testPseudoMethodThrowsSuppressedAtCallSite(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method void doIt()
                 */
                class Foo {
                    public function __call(string $name, array $args): void {}
                }

                class Caller {
                    public function trigger(): void {
                        /** @psalm-suppress MissingThrowsDocblock */
                        (new Foo())->doIt(); // throws RuntimeException, injected into the storage below
                    }
                }',
        );

        $this->analyzeWithPluginInjectedThrows('somefile.php', 'foo', 'doit', false, RuntimeException::class);
    }

    /**
     * @see https://github.com/vimeo/psalm/issues/11842
     */
    public function testPseudoMethodThrowsDocumentedByCaller(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method void doIt()
                 */
                class Foo {
                    public function __call(string $name, array $args): void {}
                }

                class Caller {
                    /**
                     * @throws \RuntimeException
                     */
                    public function trigger(): void {
                        (new Foo())->doIt(); // throws RuntimeException, injected into the storage below
                    }
                }',
        );

        $this->analyzeWithPluginInjectedThrows('somefile.php', 'foo', 'doit', false, RuntimeException::class);
    }

    /**
     * @see https://github.com/vimeo/psalm/issues/11842
     *
     * First-class callable creates a closure without invoking the method, so throws
     * must not propagate at the creation site. Regression guard for the early-return
     * before the merge in MissingMethodCallHandler::handleMagicMethod.
     */
    public function testPseudoMethodThrowsNotPropagatedForFirstClassCallable(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method void doIt()
                 */
                class Foo {
                    public function __call(string $name, array $args): void {}
                }

                class Caller {
                    public function trigger(): Closure {
                        return (new Foo())->doIt(...);
                    }
                }',
        );

        $this->analyzeWithPluginInjectedThrows('somefile.php', 'foo', 'doit', false, RuntimeException::class);
    }

    /**
     * @see https://github.com/vimeo/psalm/issues/11842
     *
     * Regression guard for the FCC early-return in
     * MissingMethodCallHandler::handleMissingOrMagicMethod (use_phpdoc_method_without_magic_or_parent path).
     */
    public function testPseudoMethodThrowsNotPropagatedForFirstClassCallableWithoutMagicCall(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        Config::getInstance()->check_for_throws_docblock = true;
        Config::getInstance()->use_phpdoc_method_without_magic_or_parent = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method void doIt()
                 */
                class Foo {}

                class Caller {
                    public function trigger(): Closure {
                        return (new Foo())->doIt(...);
                    }
                }',
        );

        $this->analyzeWithPluginInjectedThrows('somefile.php', 'foo', 'doit', false, RuntimeException::class);
    }

    /**
     * @see https://github.com/vimeo/psalm/issues/11842
     */
    public function testPseudoMethodThrowsCaughtByTryCatch(): void
    {
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method void doIt()
                 */
                class Foo {
                    public function __call(string $name, array $args): void {}
                }

                class Caller {
                    public function trigger(): void {
                        try {
                            (new Foo())->doIt();
                        } catch (\RuntimeException $e) {
                        }
                    }
                }',
        );

        $this->analyzeWithPluginInjectedThrows('somefile.php', 'foo', 'doit', false, RuntimeException::class);
    }

    /**
     * @see https://github.com/vimeo/psalm/issues/11842
     *
     * A return type provider for the class short-circuits the regular pseudo-method branch.
     */
    public function testPseudoMethodThrowsPropagatedWithReturnTypeProvider(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->project_analyzer->getCodebase()->methods->return_type_provider->registerClosure(
            'Foo',
            static fn(): Union => Type::getVoid(),
        );

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method void doIt()
                 */
                class Foo {
                    public function __call(string $name, array $args): void {}
                }

                class Caller {
                    public function trigger(): void {
                        (new Foo())->doIt(); // throws RuntimeException, injected into the storage below
                    }
                }',
        );

        $this->analyzeWithPluginInjectedThrows('somefile.php', 'foo', 'doit', false, RuntimeException::class);
    }

    /**
     * @see https://github.com/vimeo/psalm/issues/11842
     *
     * parent::doIt() on a pseudo-method is forwarded as an instance call on a cloned context.
     */
    public function testPseudoMethodThrowsPropagatedViaParentCall(): void
    {
        $this->expectExceptionMessage('MissingThrowsDocblock');
        $this->expectException(CodeException::class);
        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method void doIt()
                 */
                class Foo {
                    public function __call(string $name, array $args): void {}
                }

                class Bar extends Foo {
                    public function trigger(): void {
                        parent::doIt(); // throws RuntimeException, injected into the storage below
                    }
                }',
        );

        $this->analyzeWithPluginInjectedThrows('somefile.php', 'foo', 'doit', false, RuntimeException::class);
    }

    /**
     * @see https://github.com/vimeo/psalm/issues/11842
     */
    public function testPseudoStaticMethodThrowsNotPropagatedForFirstClassCallable(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        Config::getInstance()->check_for_throws_docblock = true;

        $this->addFile(
            'somefile.php',
            '<?php
                /**
                 * @method static void doIt()
                 */
                class Foo {
                    public static function __callStatic(string $name, array $args): void {}
                }

                class Caller {
                    public function trigger(): Closure {
                        return Foo::doIt(...);
                    }
                }',
        );

        $this->analyzeWithPluginInjectedThrows('somefile.php', 'foo', 'doit', true, RuntimeException::class);
    }

    /**
     * Simulates a plugin that declares throws on a synthesised pseudo-method: scans the file,
     * adds $exception_class to the pseudo-method's MethodStorage::$throws, then analyzes.
     *
     * @param lowercase-string $fq_class_name_lc
     * @param lowercase-string $method_name_lc
     * @param class-string<Throwable> $exception_class
     */
    private function analyzeWithPluginInjectedThrows(
        string $file_path,
        string $fq_class_name_lc,
        string $method_name_lc,
        bool $is_static,
        string $exception_class,
    ): void {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->addFilesToAnalyze([$file_path => $file_path]);
        $codebase->scanFiles();

        $class_storage = $codebase->classlike_storage_provider->get($fq_class_name_lc);
        $method_storage = $is_static
            ? $class_storage->pseudo_static_methods[$method_name_lc]
            : $class_storage->pseudo_methods[$method_name_lc];
        $method_storage->throws[$exception_class] = true;

        $codebase->config->visitStubFiles($codebase);

        $file_analyzer = new FileAnalyzer(
            $this->project_analyzer,
            $file_path,
            $codebase->config->shortenFileName($file_path),
        );
        $file_analyzer->analyze(new Context());

        IssueBuffer::processUnusedSuppressions($codebase->file_provider);
    }
}
