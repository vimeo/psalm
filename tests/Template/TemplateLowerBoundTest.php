<?php

declare(strict_types=1);

namespace Psalm\Tests\Template;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\IncludeCollector;
use Psalm\Internal\Provider\Providers;
use Psalm\IssueBuffer;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Tests\TestCase;
use Psalm\Tests\TestConfig;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function dirname;
use function getcwd;

use const DIRECTORY_SEPARATOR;

/**
 * Lower bounds of type templates (`@template T super Cat`, #15097): a value of the lower bound fits the template, a
 * type argument must be a supertype of the lower bound, and an inferred template gets the lower bound as one more
 * lower bound (Hack's rule: `keep(1)` is `1|Cat`). The fixtures in
 * bin/hack-conformance/fixtures/type_parameter_lower_bounds/ assert the verdicts of HHVM where Hack has the construct;
 * the cases here pin types and messages, and what Hack has no construct for. Grouped by behaviour: parsing, invalid
 * declarations, explicit type arguments, bodies, inference, construction and overrides.
 */
final class TemplateLowerBoundTest extends TestCase
{
    use InvalidCodeAnalysisTestTrait;
    use ValidCodeAnalysisTestTrait;

    /** The hierarchy most cases share: `Kitten` and `Dog` can be extended, an `Animal` eats, a `Cat` meows */
    private const ANIMAL_HIERARCHY = '<?php
        class Animal { public function eat(): void {} }
        class Cat extends Animal { public function meow(): void {} }
        class Kitten extends Cat {}
        class Dog extends Animal {}';

    private const ANIMAL_SINK = self::ANIMAL_HIERARCHY . '

        /** @template T super Cat */
        final class Sink {
            /** @param T $v */
            public function put(mixed $v): void {}
        }';

    private const ANIMALS = '<?php
        class Animal {}
        class Cat extends Animal { public function meow(): void {} }
        final class Kitten extends Cat {}
        final class Dog extends Animal {}
        ';

    /**
     * The first issue of the snippet has the issue type, and its message contains the text: for the cases where the
     * issue type alone could come from elsewhere.
     */
    #[DataProvider('providerInvalidCodeWithMessage')]
    public function testInvalidCodeWithMessage(string $code, string $issue_type, string $message): void
    {
        $this->project_analyzer->getConfig()->throw_exception = false;
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $issues = IssueBuffer::getIssuesDataForFile($file_path);

        self::assertNotSame([], $issues, 'No issue was reported');
        self::assertSame($issue_type, $issues[0]->type, $issues[0]->message);
        self::assertStringContainsString($message, $issues[0]->message);
    }

    /**
     * @return iterable<string, array{code: string, issue_type: string, message: string}>
     * @psalm-pure
     */
    public static function providerInvalidCodeWithMessage(): iterable
    {
        return [
            // parsing
            'upperBoundThenLowerBoundRejectsKitten' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T of Animal super Cat */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /** @param Sink<Kitten> $s */
                    function f(Sink $s): void {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat, type Kitten given',
            ],
            'lowerBoundThenUpperBoundRejectsKitten' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat of Animal */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /** @param Sink<Kitten> $s */
                    function f(Sink $s): void {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat, type Kitten given',
            ],
            'upperBoundThenLowerBoundRejectsMixed' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T of Animal super Cat */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /** @param Sink<mixed> $s */
                    function f(Sink $s): void {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects type Animal, type mixed given',
            ],
            'lowerBoundThenUpperBoundRejectsMixed' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat of Animal */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /** @param Sink<mixed> $s */
                    function f(Sink $s): void {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects type Animal, type mixed given',
            ],
            'descriptionKeepsTheLowerBound' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat the item type */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /** @param Sink<int> $s */
                    function f(Sink $s): void {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat, type int given',
            ],

            // invalid declarations
            'defaultBelowLowerBound' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /**
                     * @template A
                     * @template T of Animal super Cat = Kitten
                     */
                    final class Pair {}',
                'issue_type' => 'InvalidDocblock',
                'message' => 'The lower bound Cat of template T is not within its default Kitten',
            ],
            'lowerBoundOutsideUpperBound' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T of int super Cat */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }',
                'issue_type' => 'InvalidDocblock',
                'message' => 'The lower bound Cat of template T is not within its bound int',
            ],
            'classLowerBoundWithInvalidTypeArgument' => [
                'code' => '<?php
                    /** @template E of object */
                    final class Box {}

                    /** @template T super Box<int> */
                    final class Wrap {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'Extended template param E of Box<int> expects type object, type int given',
            ],
            'functionLowerBoundWithInvalidTypeArgument' => [
                'code' => '<?php
                    /** @template E of object */
                    final class Box {}

                    /** @template T super Box<int> */
                    function f(): void {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'Extended template param E of Box<int> expects type object, type int given',
            ],
            'methodLowerBoundWithNestedInvalidTypeArgument' => [
                'code' => '<?php
                    /** @template E of object */
                    final class Box {}

                    final class C {
                        /**
                         * @template T super list<Box<int>>
                         * @param T $v
                         */
                        public function f(mixed $v): void {}
                    }',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'Extended template param E of Box<int> expects type object, type int given',
            ],

            // explicit type arguments
            'sinkOfInt' => [
                'code' => self::ANIMAL_SINK . '

                    /** @param Sink<int> $s */
                    function f(Sink $s): void {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'Extended template param T of Sink<int> expects a supertype of Cat, type int given',
            ],
            'sinkOfKitten' => [
                'code' => self::ANIMAL_SINK . '

                    /** @param Sink<Kitten> $s */
                    function f(Sink $s): void {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'Extended template param T of Sink<Kitten> expects a supertype of Cat, type Kitten given',
            ],
            'extendsInt' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat */
                    abstract class Sink {
                        /** @param T $v */
                        abstract public function put(mixed $v): void;
                    }

                    /** @extends Sink<int> */
                    final class IntSink extends Sink {
                        public function put(mixed $v): void {}
                    }',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat, type int given',
            ],
            'implementsInt' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat */
                    interface Sink {
                        /** @param T $v */
                        public function put(mixed $v): void;
                    }

                    /** @implements Sink<int> */
                    final class IntSink implements Sink {
                        public function put(mixed $v): void {}
                    }',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat, type int given',
            ],
            'useInt' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat */
                    trait Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    final class IntSink {
                        /** @use Sink<int> */
                        use Sink;
                    }',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat, type int given',
            ],
            'extendsUnboundedTemplate' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat */
                    class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /**
                     * @template U
                     * @extends Sink<U>
                     */
                    final class Child extends Sink {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat',
            ],
            'extendsTemplateWithUnrelatedLowerBound' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat */
                    class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /**
                     * @template U super Dog
                     * @extends Sink<U>
                     */
                    final class Child extends Sink {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat',
            ],
            'extendsTemplateWithUpperBoundOnly' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat */
                    class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /**
                     * @template U of Cat
                     * @extends Sink<U>
                     */
                    final class Child extends Sink {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat',
            ],
            'propertyTypeArgument' => [
                'code' => self::ANIMAL_SINK . '

                    final class Holder {
                        /** @var Sink<int>|null */
                        public ?Sink $sink = null;
                    }',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat, type int given',
            ],
            'returnTypeArgument' => [
                'code' => self::ANIMAL_SINK . '

                    /** @return Sink<int> */
                    function f(): Sink {
                        throw new Exception();
                    }',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat, type int given',
            ],
            'classStringArgument' => [
                'code' => self::ANIMAL_SINK . '

                    /** @param class-string<Sink<int>> $class */
                    function f(string $class): void {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat, type int given',
            ],
            'typeAliasArgument' => [
                'code' => self::ANIMAL_SINK . '

                    /** @psalm-type IntSink = Sink<int> */
                    final class Sinks {
                        /** @param IntSink $s */
                        public function f(Sink $s): void {}
                    }',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat, type int given',
            ],
            'covariantProjectionOfInt' => [
                'code' => self::ANIMAL_SINK . '

                    /** @param Sink<covariant int> $s */
                    function f(Sink $s): void {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat',
            ],
            'contravariantProjectionOfInt' => [
                'code' => self::ANIMAL_SINK . '

                    /** @param Sink<contravariant int> $s */
                    function f(Sink $s): void {}',
                'issue_type' => 'InvalidTemplateParam',
                'message' => 'expects a supertype of Cat',
            ],
        ];
    }

    /**
     * A stub declaring a function without the lower bound of the code it overrides drops that lower bound
     */
    public function testStubDropsTheLowerBoundOfTheFunctionItOverrides(): void
    {
        self::assertSame('1', $this->analyzeWithStub(
            'template_lower_bound_override.phpstub',
            '<?php
                final class Cat {}
                /**
                 * @template T super Cat
                 * @param T $v
                 * @return T
                 */
                function dropsLowerBound(mixed $v): mixed { return $v; }
                $x = dropsLowerBound(1);',
        ));
    }

    /**
     * A stub that overrides a method of a class without declaring its templates keeps their lower bounds
     */
    public function testPartialStubKeepsTheLowerBoundOfTheClass(): void
    {
        self::assertSame('list{Cat, int<1, max>}', $this->analyzeWithStub(
            'template_lower_bound_partial_override.phpstub',
            '<?php
                $holder = new PartialHolder(new Kitten());
                $x = [$holder->get(), $holder->size()];',
            // a stub doesn't override a class of the project
            '<?php
                class Cat {}
                final class Kitten extends Cat {}
                /** @template T super Cat */
                final class PartialHolder {
                    /** @param T $v */
                    public function __construct(public mixed $v) {}
                    /** @return T */
                    public function get(): mixed { return $this->v; }
                    public function size(): int { return 1; }
                }',
        ));
    }

    /**
     * A stub's lower bound is kept as it is, as its upper bounds and defaults are, even when it is invalid
     */
    public function testStubKeepsAnInvalidLowerBound(): void
    {
        self::assertSame('1|StubOnlyClass', $this->analyzeWithStub(
            'template_lower_bound_invalid.phpstub',
            '<?php
                $x = keepsInvalidLowerBound(1);',
        ));
    }

    /**
     * With allFunctionsGlobal, a function of the project is validated as any other, not as one of a stub
     */
    public function testGlobalFunctionLowerBoundIsValidated(): void
    {
        $config = TestConfig::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm errorLevel="1" allFunctionsGlobal="true">
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
            </psalm>',
        );
        $this->project_analyzer = new ProjectAnalyzer(
            $config,
            new Providers($this->file_provider, new FakeParserCacheProvider()),
        );
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $config->setIncludeCollector(new IncludeCollector());
        $this->project_analyzer->getCodebase()->all_functions_global = true;

        // a path the project dirs allow on any OS: whether the function is the project's is read from it
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, '<?php
            /** @template T of int super string */
            function f(): void {}');

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('The lower bound string of template T is not within its bound int');
        $this->analyzeFile($file_path, new Context());
    }

    /**
     * A function declared in several files, each conditionally, has the lower bound of the declaration each file uses
     */
    public function testConditionalDeclarationsKeepTheirOwnLowerBounds(): void
    {
        $this->addSourceFiles([
            'cat.php' => 'final class Cat {}',
            'first.php' => self::declareKeep(' super int') . '$x = keep("s");',
            'second.php' => self::declareKeep(' super Cat') . '$x = keep("s");',
            'third.php' => self::declareKeep('') . '$x = keep("s");',
        ]);

        foreach (['first.php' => "'s'|int", 'second.php' => "'s'|Cat", 'third.php' => "'s'"] as $file => $type) {
            $context = new Context();
            $this->analyzeFile(self::getSourcePath($file), $context);
            self::assertSame($type, $context->vars_in_scope['$x']->getId(), $file);
        }
    }

    /**
     * An included file has the lower bound of its own declaration, and leaves the including file the one of its own
     */
    public function testConditionalDeclarationKeepsItsLowerBoundAfterAnInclude(): void
    {
        $this->addSourceFiles([
            'inc.php' => self::declareKeep(' super int') . '$included = keep("s");',
            'root.php' => 'final class Cat {}' . self::declareKeep(' super Cat', 'return new Cat();') . '
                $before = keep("s");
                include __DIR__ . "/inc.php";
                $after = keep("s");',
        ]);

        $context = new Context();
        $this->analyzeFile(self::getSourcePath('root.php'), $context);

        self::assertSame("'s'|Cat", $context->vars_in_scope['$before']->getId());
        self::assertSame("'s'|int", $context->vars_in_scope['$included']->getId());
        self::assertSame("'s'|Cat", $context->vars_in_scope['$after']->getId());
    }

    /**
     * A trait calls the function its own file declares, whatever the file of the class using it declares
     */
    public function testConditionalDeclarationOfTheFileOfATrait(): void
    {
        $this->addSourceFiles([
            'Trait.php' => self::declareKeep(' super int') . '
                trait Keeps { public function f(): string { return keep("s"); } }',
            'other.php' => self::declareKeep(''),
            'C.php' => 'final class C { use Keeps; }',
        ]);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage("'s'|int");
        $this->analyzeFile(self::getSourcePath('C.php'), new Context());
    }

    /**
     * An include in a trait leaves the file of the class using it the lower bound of its own declaration
     */
    public function testConditionalDeclarationAfterATraitWithAnInclude(): void
    {
        $this->addSourceFiles([
            'empty.php' => 'echo 1;',
            'Trait.php' => self::declareKeep('') . '
                trait Includes { public function f(): void { include __DIR__ . "/empty.php"; } }',
            'C.php' => self::declareKeep(' super int') . '
                final class C { use Includes; }
                final class D { public function g(): string { return keep("s"); } }',
        ]);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage("'s'|int");
        $this->analyzeFile(self::getSourcePath('C.php'), new Context());
    }

    /**
     * @param array<string, string> $files the code of each file, by name
     */
    private function addSourceFiles(array $files): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        foreach ($files as $name => $code) {
            $this->addFile(self::getSourcePath($name), '<?php ' . $code);
        }
    }

    private static function getSourcePath(string $name): string
    {
        return (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * @psalm-pure
     */
    private static function declareKeep(string $bounds, string $body = 'return $v;'): string
    {
        return '
            if (!function_exists("keep")) {
                /**
                 * @template T' . $bounds . '
                 * @param T $v
                 * @return T
                 */
                function keep(mixed $v): mixed { ' . $body . ' }
            }
            ';
    }

    /**
     * @return string the type of `$x` after the code
     */
    private function analyzeWithStub(string $stub, string $code, ?string $vendor_code = null): string
    {
        $config = TestConfig::loadFromXML(
            dirname(__DIR__, 2),
            '<?xml version="1.0"?>
            <psalm errorLevel="1">
                <projectFiles>
                    <directory name="src" />
                </projectFiles>
                <stubs>
                    <file name="tests/fixtures/stubs/' . $stub . '" />
                </stubs>
            </psalm>',
        );
        $this->project_analyzer = new ProjectAnalyzer(
            $config,
            new Providers($this->file_provider, new FakeParserCacheProvider()),
        );
        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $config->setIncludeCollector(new IncludeCollector());
        $config->visitComposerAutoloadFiles($this->project_analyzer, null);

        if ($vendor_code !== null) {
            $this->addFile((string) getcwd() . '/vendor/library.php', $vendor_code);
        }

        $file_path = (string) getcwd() . '/src/somefile.php';
        $this->addFile($file_path, $code);

        $context = new Context();
        $this->analyzeFile($file_path, $context);

        return $context->vars_in_scope['$x']->getId();
    }

    /**
     * @psalm-pure
     */
    #[Override]
    public static function providerValidCodeParse(): iterable
    {
        return [
            // parsing
            'psalmTemplateTag' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @psalm-template T super Cat */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /** @param Sink<Animal> $s */
                    function f(Sink $s): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'phpstanTemplateTag' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @phpstan-template T super Cat */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /** @param Sink<Animal> $s */
                    function f(Sink $s): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'covariantTemplateTag' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template-covariant T super Cat */
                    final class Source {
                        /** @return T */
                        public function get(): mixed {
                            throw new Exception();
                        }
                    }

                    /** @param Source<Animal> $s */
                    function f(Source $s): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'contravariantTemplateTag' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template-contravariant T super Cat */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /** @param Sink<Animal> $s */
                    function f(Sink $s): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'upperBoundThenLowerBound' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T of Animal super Cat */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /** @param Sink<Animal> $s */
                    function f(Sink $s): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'lowerBoundThenUpperBound' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat of Animal */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /** @param Sink<Animal> $s */
                    function f(Sink $s): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'defaultWithinBothBounds' => [
                'code' => self::ANIMAL_HIERARCHY . '
                    /**
                     * @template A
                     * @template T of Animal super Kitten = Cat
                     */
                    final class Pair {
                        /** @return T */
                        public function second(): mixed { throw new Exception(); }
                    }
                    /** @return Pair<int> */
                    function makePair(): Pair { throw new Exception(); }
                    $second = makePair()->second();',
                'assertions' => [
                    '$second===' => 'Cat',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'descriptionAfterLowerBound' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat the item type */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /** @param Sink<Animal> $s */
                    function f(Sink $s): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'psalmTemplateTagWinsWhole' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /**
                     * @template T of Cat
                     * @psalm-template T super Cat
                     */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    /** @param Sink<Animal> $s */
                    function f(Sink $s): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'capitalisedKeywordAfterBoundIsDescription' => [
                'code' => self::ANIMALS . '
                    /** @template T of Animal Super class description */
                    final class Described {}
                    /** @param Described<Cat> $d */
                    function described(Described $d): void {}',
            ],
            'spacedArrayBeforeTheLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template T of int [] super int[] */
                    final class Rows {}
                    /** @param Rows<int[]> $r */
                    function rows(Rows $r): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],

            // explicit type arguments
            'sinkOfCatOrInt' => [
                'code' => self::ANIMAL_SINK . '

                    /** @param Sink<Cat|int> $s */
                    function f(Sink $s): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'extendsAnimal' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat */
                    abstract class Sink {
                        /** @param T $v */
                        abstract public function put(mixed $v): void;
                    }

                    /** @extends Sink<Animal> */
                    final class AnimalSink extends Sink {
                        public function put(mixed $v): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'implementsAnimal' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat */
                    interface Sink {
                        /** @param T $v */
                        public function put(mixed $v): void;
                    }

                    /** @implements Sink<Animal> */
                    final class AnimalSink implements Sink {
                        public function put(mixed $v): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'useAnimal' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super Cat */
                    trait Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }

                    final class AnimalSink {
                        /** @use Sink<Animal> */
                        use Sink;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'projectedTypeArgumentAboveGenericLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template T */
                    final class Box {}
                    /** @template T super Box<Cat> */
                    final class Sink {}
                    /** @param Sink<Box<covariant Animal>> $s */
                    function covariantSink(Sink $s): void {}
                    /** @param Sink<Box<*>> $s */
                    function starSink(Sink $s): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateSatisfiesClassStringLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template T super class-string<Cat> */
                    interface Base {}

                    /**
                     * @template T of object super Cat
                     * @extends Base<class-string<T>>
                     */
                    interface Child extends Base {}

                    /** @extends Base<class-string<Animal>> */
                    interface Concrete extends Base {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateWithSubClassLowerBoundSatisfiesClassStringLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template T super class-string<Kitten> */
                    interface Base {}

                    /**
                     * @template T of object super Cat
                     * @extends Base<class-string<T>>
                     */
                    interface Child extends Base {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateBoundedByTemplateSatisfiesLowerBound' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @template A of object */
                    interface Base {
                        /**
                         * @template B super class-string<A>
                         * @param Box<B> $v
                         */
                        public function put(Box $v): void;
                    }

                    /**
                     * @template T of object
                     * @template U of T
                     * @param Base<U> $base
                     * @param Box<class-string<T>> $box
                     */
                    function pass(Base $base, Box $box): void {
                        $base->put($box);
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateWithUnknownObjectLowerBound' => [
                'code' => '<?php
                    /** @template T super class-string<callable-object> */
                    interface Base {}

                    /**
                     * @template T of object super callable-object
                     * @extends Base<class-string<T>>
                     */
                    interface Child extends Base {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateInterfaceAndEnumLowerBound' => [
                'code' => '<?php
                    interface Marker {}
                    enum Suit { case Hearts; }

                    /** @template T super interface-string<Marker> */
                    interface IfaceBase {}

                    /**
                     * @template T of object super Marker
                     * @extends IfaceBase<interface-string<T>>
                     */
                    interface IfaceChild extends IfaceBase {}

                    /** @template T super enum-string<Suit> */
                    interface EnumBase {}

                    /**
                     * @template T of object super Suit
                     * @extends EnumBase<enum-string<T>>
                     */
                    interface EnumChild extends EnumBase {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],

            // bodies
            'starOfChildTakesItsLowerBoundThroughInheritedMethod' => [
                'code' => '<?php
                    /** @template E */
                    class ParentBox {
                        /** @param E $v */
                        public function put(mixed $v): void {}
                    }
                    /**
                     * @template T super int
                     * @extends ParentBox<T>
                     */
                    final class ChildBox extends ParentBox {}
                    /** @param ChildBox<*> $b */
                    function insert(ChildBox $b): void { $b->put(1); }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'starPutsCat' => [
                'code' => self::ANIMAL_SINK . '

                    /** @param Sink<*> $s */
                    function f(Sink $s): void {
                        $s->put(new Cat());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'starOfSiblingTakesTheLowerBoundInAReadBound' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T of Animal super Cat
                     * @template U of callable(T): void
                     */
                    interface Handler {
                        /** @return U */
                        public function handler(): callable;
                    }
                    /** @param Handler<*, contravariant callable(Animal): void> $h */
                    function f(Handler $h): void {
                        $handler = $h->handler();
                        $handler(new Cat());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'covariantAnimalPutsCat' => [
                'code' => self::ANIMAL_SINK . '

                    /** @param Sink<covariant Animal> $s */
                    function f(Sink $s): void {
                        $s->put(new Cat());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'contravariantAnimalPutsAnimal' => [
                'code' => self::ANIMAL_SINK . '

                    /** @param Sink<contravariant Animal> $s */
                    function f(Sink $s): void {
                        $s->put(new Animal());
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traitMethodTemplateBoundedByTraitTemplate' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T */
                    trait Keeps {
                        /**
                         * @template U super T
                         * @param U $u
                         * @return U
                         */
                        public function m(mixed $u): mixed {
                            return $u;
                        }
                    }

                    final class CatKeeper {
                        /** @use Keeps<Cat> */
                        use Keeps;
                    }

                    $x = (new CatKeeper())->m(1);',
                'assertions' => [
                    '$x===' => '1|Cat',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classTemplateValueFitsMethodTemplateWithItAsLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template-contravariant T */
                    interface Consumer {
                        /** @param T $t */
                        public function take(mixed $t): void;
                    }
                    /** @template T */
                    final class Holder {
                        /** @param T $value */
                        public function __construct(private mixed $value) {}
                        /**
                         * @template U super T
                         * @param U $u
                         * @return U
                         */
                        public function m(mixed $u): mixed { return $this->value; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'nullAndFalseLowerBoundsInBody' => [
                'code' => '<?php
                    /** @template T super null */
                    final class NullSink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                        public function clear(): void { $this->put(null); }
                    }
                    /** @template T super false */
                    final class FalseSink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                        public function clear(): void { $this->put(false); }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traitSelfLowerBoundIsTheUsingClass' => [
                'code' => '<?php
                    trait Keeps {
                        /**
                         * @template T super self
                         * @param T $value
                         * @return T
                         */
                        public function keep(mixed $value): mixed { return $value; }
                    }
                    final class First { use Keeps; }
                    final class Second { use Keeps; }
                    $x = (new First())->keep(1);
                    $y = (new Second())->keep(1);',
                'assertions' => [
                    '$x===' => '1|First',
                    '$y===' => '1|Second',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traitSelfLowerBoundOfCallback' => [
                'code' => '<?php
                    trait Runner {
                        /**
                         * @template T super self
                         * @param callable(T): void $f
                         */
                        public function run(callable $f): void { $f($this); }
                    }
                    final class A { use Runner; }
                    (new A())->run(function (A $a): void {});',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traitLowerBoundNamesTheUsingClassAtAnyDepth' => [
                'code' => '<?php
                    class Base {}
                    trait Makes {
                        /**
                         * @template T super list<self>
                         * @param T $x
                         * @return T
                         */
                        public function all(mixed $x): mixed { return [$this]; }
                        /**
                         * @template T super parent
                         * @param T $x
                         * @return T
                         */
                        public function up(mixed $x): mixed { return new Base(); }
                    }
                    final class Child extends Base { use Makes; }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inheritedDocblockBindsTheLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template E */
                    interface Source {
                        /**
                         * @template U super E
                         * @param callable(U): void $cb
                         * @return U
                         */
                        public function run(callable $cb): mixed;
                    }
                    /** @implements Source<Cat> */
                    final class CatSource implements Source {
                        public function run(callable $cb): mixed {
                            $cb(new Cat());
                            return new Cat();
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inheritedStaticLowerBoundIsTheCalledClass' => [
                'code' => '<?php
                    class Base {
                        /**
                         * @template T super static
                         * @param callable(T): void $f
                         */
                        public function run(callable $f): void { $f($this); }
                    }
                    final class Child extends Base {}
                    (new Child())->run(function (Child $c): void {});',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateBodyAcceptsLiteralGetClassAndTemplateClassString' => [
                'code' => self::ANIMALS . '
                    interface Marker {}
                    enum Suit { case Hearts; }

                    /**
                     * @template T of object super Cat
                     * @return class-string<T>
                     */
                    function fromLiteral(): string {
                        return Cat::class;
                    }

                    /**
                     * @template T of object super Cat
                     * @return class-string<T>
                     */
                    function fromGetClass(Cat $cat): string {
                        return get_class($cat);
                    }

                    /**
                     * @template T of object super Cat
                     * @template U of Cat
                     * @param class-string<U> $cls
                     * @return class-string<T>
                     */
                    function fromTemplateClassString(string $cls): string {
                        return $cls;
                    }

                    /**
                     * @template T of object super Marker
                     * @return interface-string<T>
                     */
                    function fromInterfaceLiteral(): string {
                        return Marker::class;
                    }

                    /**
                     * @template T of object super Suit
                     * @return enum-string<T>
                     */
                    function fromEnumLiteral(): string {
                        return Suit::class;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],

            // inference
            'argumentIsJoinedWithTheLowerBound' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super Cat
                     * @param T $v
                     * @return T
                     */
                    function keep(mixed $v): mixed { return $v; }
                    $cat = keep(new Cat());
                    $kitten = keep(new Kitten());
                    $animal = keep(new Animal());
                    $int = keep(1);
                    $null = keep(null);',
                'assertions' => [
                    '$cat===' => 'Cat',
                    '$kitten===' => 'Cat',
                    '$animal===' => 'Animal',
                    '$int===' => '1|Cat',
                    '$null===' => 'Cat|null',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'namespacedFunctionAndClass' => [
                'code' => '<?php
                    namespace Zoo {
                        final class Cat {}
                    }
                    namespace App {
                        use Zoo\Cat;

                        /**
                         * @template T super Cat
                         * @param T $v
                         * @return T
                         */
                        function keep(mixed $v): mixed { return $v; }

                        $x = keep(1);
                    }',
                'assertions' => [
                    '$x===' => '1|Zoo\Cat',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'callableWithoutSignatureGivesTheUpperBound' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super Cat
                     * @param callable(): T $f
                     * @return T
                     */
                    function run(callable $f): mixed { return $f(); }
                    function test(callable $f): void {
                        $x = run($f);
                        /** @psalm-check-type-exact $x = mixed */
                        echo 1;
                    }',
                'assertions' => [],
                'ignored_issues' => ['MixedArgumentTypeCoercion', 'MixedAssignment'],
                'php_version' => '8.1',
            ],
            'literalClassStringIsNoClassStringOfATemplate' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template U super Cat::class
                     * @param U $v
                     * @return U
                     */
                    function keepName(mixed $v): mixed { return $v; }
                    /**
                     * @template T of object
                     * @param class-string<T> $name
                     */
                    function replaceName(string $name): void {
                        $r = keepName($name);
                        /** @psalm-check-type-exact $r = Cat::class|class-string<T> */
                        echo 1;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'resultOfACallGivenToAHigherOrderFunction' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super Cat
                     * @return Closure(T): T
                     */
                    function id(): Closure { return static fn(mixed $v): mixed => $v; }
                    /**
                     * @template A
                     * @template B
                     * @param list<A> $items
                     * @param callable(A): B $f
                     * @return list<B>
                     */
                    function map(array $items, callable $f): array { return array_map($f, $items); }
                    $x = map([1, 2], id());',
                'assertions' => [
                    '$x===' => 'list<1|2|Cat>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classTemplateInferredByAStaticCall' => [
                'code' => self::ANIMALS . '
                    /** @template T super Cat */
                    final class Box {
                        /**
                         * @param T $v
                         * @return T
                         */
                        public static function pick(mixed $v): mixed { return new Cat(); }
                    }
                    $x = Box::pick(1);',
                'assertions' => [
                    '$x===' => '1|Cat',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'classTemplateInAClosureGivenToTheConstructor' => [
                'code' => self::ANIMALS . '
                    /** @template T super Cat */
                    final class Events {
                        /**
                         * @param T $v
                         * @param Closure(T): void $f
                         */
                        public function __construct(mixed $v, Closure $f) { $f($v); $f(new Cat()); }
                    }
                    new Events("a", function ($v): void {
                        /** @psalm-check-type-exact $v = "a"|Cat */
                        echo 1;
                    });',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'noEvidenceIsTheLowerBound' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /**
                     * @template T super Cat
                     * @return list<T>
                     */
                    function mk(): array {
                        return [];
                    }

                    $x = mk();',
                'assertions' => [
                    '$x===' => 'list<Cat>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'joinKeepsIntWithFloatLowerBound' => [
                'code' => '<?php
                    /**
                     * @template T super float
                     * @param T $value
                     * @return T
                     */
                    function keepFloat(mixed $value): mixed { return $value; }
                    $x = keepFloat(1);
                    /** @template T super float */
                    final class Holder {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }
                    $y = (new Holder(1))->value;',
                'assertions' => [
                    '$x===' => '1|float',
                    '$y===' => '1|float',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'joinKeepsTheShapeOfTheValue' => [
                'code' => '<?php
                    /**
                     * @template T super list<float>
                     * @param T $v
                     * @return T
                     */
                    function keepList(mixed $v): mixed { return $v; }
                    /** @return list<int> */
                    function ints(): array { return [1]; }
                    $x = keepList(ints());',
                'assertions' => [
                    '$x===' => 'list<float|int>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'joinKeepsAnObjectCastToTheStringLowerBound' => [
                'code' => '<?php
                    final class Stringy {
                        public function __toString(): string { return "x"; }
                    }
                    /**
                     * @template T super string
                     * @param T $value
                     * @return T
                     */
                    function keep(mixed $value): mixed { return $value; }
                    $x = keep(new Stringy());',
                'assertions' => [
                    '$x===' => 'Stringy|string',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'typeVariableLowerBoundKeepsTheArgument' => [
                'code' => self::ANIMALS . '
                    /** @template T */
                    final class Holder {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}
                        /**
                         * @template U super T
                         * @param U $v
                         * @return U
                         */
                        public function keep(mixed $v): mixed { return $v; }
                    }
                    $x = (new Holder(new Cat()))->keep(1);',
                'assertions' => [
                    '$x===' => '1|Cat',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'methodTemplate' => [
                'code' => self::ANIMALS . '
                    final class Keeper {
                        /**
                         * @template U super Cat
                         * @param U $u
                         * @return U
                         */
                        public function m(mixed $u): mixed { return $u; }
                        /**
                         * @template U super Cat
                         * @param U $u
                         * @return U
                         */
                        public static function s(mixed $u): mixed { return $u; }
                    }
                    $x = (new Keeper())->m(1);
                    $y = Keeper::s(1);',
                'assertions' => [
                    '$x===' => '1|Cat',
                    '$y===' => '1|Cat',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallable' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /**
                     * @template T super Cat
                     * @param T $v
                     * @return T
                     */
                    function keep(mixed $v): mixed {
                        return $v;
                    }

                    $f = keep(...);
                    $x = $f(1);',
                'assertions' => [
                    '$x===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            // the closure of a function whose template has a lower bound has the template's bound, not its default
            'firstClassCallableOfLowerBoundIsItsBound' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super Cat = Animal
                     * @return list<T>
                     */
                    function makeList(): array { return []; }
                    $f = makeList(...);
                    $x = $f();
                    /**
                     * @template T super Cat = Animal
                     * @param (callable(): T)|null $g
                     * @return list<T>
                     */
                    function optional(?callable $g): array { return $g ? [$g()] : []; }
                    $h = optional(...);
                    $y = $h(null);',
                'assertions' => [
                    '$x===' => 'list<mixed>',
                    '$y===' => 'list<mixed>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassCallableThroughSubclass' => [
                'code' => self::ANIMALS . '
                    /** @template T */
                    class Base {
                        /**
                         * @template U of T
                         * @param U $v
                         * @return U
                         */
                        public function keep(mixed $v): mixed { return $v; }
                    }
                    /** @extends Base<Animal> */
                    final class WithAnimal extends Base {}
                    $f = (new WithAnimal())->keep(...);
                    $x = $f(new Cat());',
                'assertions' => [
                    '$x===' => 'Cat',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'firstClassMethodCallableOfLowerBoundIsErased' => [
                'code' => self::ANIMALS . '
                    /** @template T */
                    class Base {
                        /**
                         * @template U super T
                         * @param U $v
                         * @return U
                         */
                        public function keep(mixed $v): mixed { return $v; }
                        /**
                         * @template U super T
                         * @param U $v
                         * @return U
                         */
                        public static function staticKeep(mixed $v): mixed { return $v; }
                    }
                    /** @extends Base<Cat> */
                    final class WithCat extends Base {}
                    $f = (new WithCat())->keep(...);
                    $x = $f(1);
                    $g = WithCat::staticKeep(...);
                    $y = $g(1);',
                'assertions' => [
                    '$x===' => 'mixed',
                    '$y===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'firstClassCallableKeepsTheOtherTemplates' => [
                'code' => self::ANIMALS . '
                    final class Pairs {
                        /**
                         * @template A super Cat
                         * @template B
                         * @param A $a
                         * @param B $b
                         * @return B
                         */
                        public static function second(mixed $a, mixed $b): mixed { return $b; }
                    }
                    /**
                     * @template A super Cat
                     * @template B
                     * @param A $a
                     * @param B $b
                     * @return B
                     */
                    function second(mixed $a, mixed $b): mixed { return $b; }
                    $f = Pairs::second(...);
                    $x = $f(1, "ok");
                    $g = second(...);
                    $y = $g(1, "ok");',
                'assertions' => [
                    '$x===' => "'ok'",
                    '$y===' => "'ok'",
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureLiteralOfLowerBoundIsErased' => [
                'code' => self::ANIMALS . '
                    $f =
                        /**
                         * @template T super Cat
                         * @template U
                         * @param T $v
                         * @param U $u
                         * @return array{T, U}
                         */
                        function (mixed $v, mixed $u): array { return [$v, $u]; };
                    $x = $f(1, 2);',
                'assertions' => [
                    '$x===' => 'list{mixed, 2}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureLiteralTemplateBoundedByAnErasedOne' => [
                'code' => self::ANIMALS . '
                    $f =
                        /**
                         * @template T of Animal super Cat
                         * @template U of T = T
                         * @param T $a
                         * @return list<U>
                         */
                        function (Animal $a): array { return []; };
                    $x = $f(new Cat());',
                'assertions' => [
                    '$f===' => 'Closure[pure]<U of Animal = Animal>(Animal):list<U>',
                    '$x===' => 'list<Animal>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            // the closure of a method has its templates at their upper bounds, also when a lower bound names the class's
            'firstClassCallableOfClassTemplateOnlyInLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template E */
                    final class Holder {
                        /**
                         * @template T super E
                         * @param T $v
                         * @return T
                         */
                        public function orValue(mixed $v): mixed { return $v; }
                    }
                    /** @return Holder<Animal> */
                    function holder(): Holder { throw new Exception(); }
                    $g = holder()->orValue(...);
                    $x = $g(1);
                    $holder = holder();
                    $h = $holder->orValue(...);
                    $y = $h(1);',
                'assertions' => [
                    '$x===' => 'mixed',
                    '$y===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            'firstClassCallableOfStaticLowerBound' => [
                'code' => '<?php
                    class Keeper {
                        /**
                         * @template T super static
                         * @param T $v
                         * @return T
                         */
                        public function keep(mixed $v): mixed { return $v; }
                    }
                    $x = (new Keeper())->keep(...)(1);',
                'assertions' => [
                    '$x===' => 'mixed',
                ],
                'ignored_issues' => ['MixedAssignment'],
                'php_version' => '8.1',
            ],
            // a closure of a function with a lower bound calls it with the template at its upper bound
            'firstClassCallableOfBoundedTemplateIsItsUpperBound' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T of Animal super Cat
                     * @param T $v
                     * @return T
                     */
                    function keep(mixed $v): mixed { return $v; }
                    $f = keep(...);
                    $x = $f(new Cat());',
                'assertions' => [
                    '$x===' => 'Animal',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'implicitByReferenceJoinsLowerBound' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super Cat
                     * @param T $x
                     */
                    function fill(mixed &$x): void {}
                    $x = 1;
                    fill($x);',
                'assertions' => [
                    '$x===' => '1|Cat',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            // what a by-reference parameter is left as is the type the return gets
            'paramOutWithoutInputIsTheLowerBound' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super Cat
                     * @param-out T $out
                     * @return T
                     */
                    function get(mixed &$out = null): mixed { $out = new Cat(); return $out; }
                    $r = get($o);',
                'assertions' => [
                    '$o===' => 'Cat',
                    '$r===' => 'Cat',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'paramOutWithoutInputIsTheDefault' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super Cat = Animal
                     * @param-out T $out
                     * @return T
                     */
                    function get(mixed &$out = null): mixed { $out = new Cat(); return $out; }
                    $r = get($o);',
                'assertions' => [
                    '$o===' => 'Animal',
                    '$r===' => 'Animal',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            // `static` in a lower bound is the class of `$this`, final or not, at any depth
            'staticLowerBoundOfFinalClass' => [
                'code' => '<?php
                    final class Keeper {
                        /**
                         * @template T super static
                         * @return T
                         */
                        public function me(): mixed { return $this; }
                        /**
                         * @template T super list<static>
                         * @return T
                         */
                        public function all(): mixed { return [$this]; }
                    }
                    /** @template T super static */
                    abstract class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }
                    /** @extends Sink<Good> */
                    final class Good extends Sink {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'lowerBoundWithinAnUpperBoundOfARelatedTemplate' => [
                'code' => '<?php
                    /**
                     * @template A
                     * @template B of A
                     */
                    final class Pair {
                        /**
                         * @template V of A super B
                         * @param V $v
                         */
                        public function put(mixed $v): void {}
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'suppressedLowerBoundIssue' => [
                'code' => '<?php
                    /**
                     * @psalm-suppress InvalidDocblock
                     * @template T of int super string
                     * @param T $v
                     */
                    function f(mixed $v): void {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            // `static` in the lower bound of a class template is the class `new` creates
            'staticLowerBoundAtNewOfFinalClass' => [
                'code' => '<?php
                    /** @template T super static */
                    final class Keeper {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}
                    }
                    $v = (new Keeper(1))->v;',
                'assertions' => [
                    '$v===' => '1|Keeper',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            // a default naming a template takes what the call infers for it, with its lower bound
            'dependentDefaultTakesTheJoin' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super Cat
                     * @template U = T
                     * @param T $v
                     * @return list<U>
                     */
                    function make(mixed $v): array { /** @var list<U> */ return [$v]; }
                    $x = make(1);',
                'assertions' => [
                    '$x===' => 'list<1|Cat>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'chainedDefaultsTakeTheJoin' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super Cat
                     * @template U = T
                     * @template V = U
                     * @param T $x
                     * @param (callable(): V)|null $cb
                     * @return list<V>
                     */
                    function make(mixed $x, ?callable $cb): array { return []; }
                    $x = make(1, null);',
                'assertions' => [
                    '$x===' => 'list<1|Cat>',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            // a property that can't be read from outside, or only after a coercion, proves no shape
            'nonPublicOrCoercedPropertyIsNoProofOfAShape' => [
                'code' => '<?php
                    final class Hidden { private int $n = 1; }
                    final class Negative { public int $n = -1; }
                    /**
                     * @template T super object{n:int}
                     * @param T $x
                     * @return T
                     */
                    function keep(mixed $x): mixed { return $x; }
                    /**
                     * @template T super object{n:positive-int}
                     * @param T $x
                     * @return T
                     */
                    function keepPositive(mixed $x): mixed { return $x; }
                    $r = keep(new Hidden());
                    $p = keepPositive(new Negative());',
                'assertions' => [
                    '$r===' => 'Hidden|object{n:int}',
                    '$p===' => 'Negative|object{n:int<1, max>}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'variadicParameterIsPartOfTheProof' => [
                'code' => '<?php
                    /**
                     * @template T super Closure(int, string):void
                     * @param T $x
                     * @return T
                     */
                    function keepTwo(mixed $x): mixed { return $x; }
                    $b = keepTwo(static function (int ...$xs): void {});',
                'assertions' => [
                    '$b===' => 'Closure[impure](int, string):void|Closure[pure](int...):void',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            // a callable given to a higher-order function infers its templates with their lower bounds
            'higherOrderCallableKeepsLowerBound' => [
                'code' => self::ANIMALS . '
                    final class OrCat {
                        /**
                         * @template T super Cat
                         * @param T $v
                         * @return T
                         */
                        public static function orCat(mixed $v): mixed { return new Cat(); }
                    }
                    /** @template T */
                    final class Lst {
                        /** @param list<T> $items */
                        public function __construct(public array $items) {}
                        /**
                         * @template B
                         * @param callable(T): B $f
                         * @return Lst<B>
                         */
                        public function map(callable $f): Lst { return new Lst(array_map($f, $this->items)); }
                    }
                    $l = new Lst([1, 2]);
                    $a = $l->map("OrCat::orCat")->items;
                    $b = $l->map(OrCat::orCat(...))->items;
                    $c = array_map(OrCat::orCat(...), [1, 2]);',
                'assertions' => [
                    '$a===' => 'list<1|2|Cat>',
                    '$b===' => 'list<1|2|Cat>',
                    '$c===' => 'list{mixed, mixed}',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'byReferenceCallableIsNoProof' => [
                'code' => '<?php
                    /**
                     * @template T super Closure(int):void
                     * @param T $x
                     * @return T
                     */
                    function keep(mixed $x): mixed { return $x; }
                    $f = keep(static function (int &$i): void {});',
                'assertions' => [
                    '$f===' => 'Closure[impure](int):void|Closure[pure](int &$_):void',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            // the lower bound is in what the call gives a by-reference argument and a closure's parameters
            'paramOutJoinsLowerBound' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super Cat
                     * @param T $v
                     * @param-out T $v
                     */
                    function fill(mixed &$v): void { $v = new Cat(); }
                    $x = 1;
                    fill($x);',
                'assertions' => [
                    '$x===' => '1|Cat',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureParamJoinsLowerBound' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super Cat
                     * @param T $v
                     * @param callable(T): void $cb
                     */
                    function each(mixed $v, callable $cb): void { $cb(new Cat()); }
                    each(1, function ($v): void {
                        /** @psalm-check-type-exact $v = 1|Cat */
                        echo 1;
                    });
                    each(new Kitten(), function (Cat $c): void {});
                    each(new Kitten(), function (mixed $c): void {});',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'closureParamOfAMethodTemplateAboveTheJoinedClassTemplate' => [
                'code' => self::ANIMALS . '
                    /** @template T super Cat */
                    final class Runner {
                        /**
                         * @template U super T
                         * @param T $x
                         * @param U $y
                         * @param callable(U): void $cb
                         */
                        public static function run(mixed $x, mixed $y, callable $cb): void { $cb($y); }
                    }
                    Runner::run(1, 2, function ($v): void {
                        /** @psalm-check-type-exact $v = 1|2|Cat */
                        echo 1;
                    });',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],

            // construction
            'holderJoinsLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template T super Cat */
                    final class Holder {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}
                    }
                    $x = (new Holder(1))->v;
                    $y = (new Holder(new Animal()))->v;',
                'assertions' => [
                    '$x===' => '1|Cat',
                    '$y===' => 'Animal',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inheritedConstructorJoinsLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template T */
                    class BaseHolder {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}
                    }
                    /**
                     * @template U super Cat
                     * @extends BaseHolder<U>
                     */
                    final class ChildHolder extends BaseHolder {}
                    $x = (new ChildHolder(1))->v;',
                'assertions' => [
                    '$x===' => '1|Cat',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],

            // overrides
            'overrideTemplateWithoutParentTemplate' => [
                'code' => self::ANIMALS . '
                    class Factory {
                        public function make(Animal $a): Animal { return $a; }
                    }
                    final class CatFactory extends Factory {
                        /**
                         * @template U of Animal super Cat
                         * @param U $a
                         * @return U
                         */
                        public function make(Animal $a): Animal { return $a; }
                    }
                    $x = (new CatFactory())->make(new Kitten());',
                'assertions' => [
                    '$x===' => 'Cat',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'selfLowerBoundOfATraitUsedByATrait' => [
                'code' => '<?php
                    trait Runs {
                        /**
                         * @template T super self
                         * @param callable(T): void $f
                         */
                        public function run(callable $f): void { $f($this); }
                    }
                    trait RunsToo { use Runs; }
                    final class Runner { use RunsToo; }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'overrideDropsLowerBound' => [
                'code' => self::ANIMALS . '
                    class Keeper {
                        /**
                         * @template U super Cat
                         * @param U $u
                         * @return U
                         */
                        public function keep(mixed $u): mixed { return $u; }
                    }
                    final class AnyKeeper extends Keeper {
                        /**
                         * @template U
                         * @param U $u
                         * @return U
                         */
                        public function keep(mixed $u): mixed { return $u; }
                    }
                    $parent = (new Keeper())->keep(1);
                    $x = (new AnyKeeper())->keep(1);',
                'assertions' => [
                    '$parent===' => '1|Cat',
                    '$x===' => '1',
                ],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traitOverrideLowersInheritedLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template T */
                    interface Keeper {
                        /**
                         * @template U super T
                         * @param U $u
                         * @return U
                         */
                        public function keep(mixed $u): mixed;
                    }
                    trait KeepsKittens {
                        /**
                         * @template U super Kitten
                         * @param U $u
                         * @return U
                         */
                        public function keep(mixed $u): mixed { return $u; }
                    }
                    /** @implements Keeper<Cat> */
                    final class CatKeeper implements Keeper {
                        use KeepsKittens;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'inheritedMethodLowersLowerBoundOfInterface' => [
                'code' => self::ANIMALS . '
                    /** @template T */
                    interface Keeper {
                        /**
                         * @template U super T
                         * @param U $u
                         * @return U
                         */
                        public function keep(mixed $u): mixed;
                    }
                    class KeepsKittens {
                        /**
                         * @template U super Kitten
                         * @param U $u
                         * @return U
                         */
                        public function keep(mixed $u): mixed { return $u; }
                    }
                    /** @implements Keeper<Cat> */
                    final class CatKeeper extends KeepsKittens implements Keeper {}',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'overrideOfConditionalReturnHasNoParentTemplate' => [
                'code' => '<?php
                    abstract class Base {
                        /** @return ($flag is true ? 1 : 0) */
                        abstract public function f(bool $flag, mixed $x): int;
                    }
                    final class Child extends Base {
                        /**
                         * @template T super string
                         * @param T $x
                         * @return ($flag is true ? 1 : 0)
                         */
                        public function f(bool $flag, mixed $x): int { return $flag ? 1 : 0; }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
            ],
            'traitOverrideLowerBoundThroughUseBinding' => [
                'code' => self::ANIMALS . '
                    /** @template T */
                    abstract class Keeper {
                        /**
                         * @template U super T
                         * @param U $u
                         * @return U
                         */
                        abstract public function keep(mixed $u): mixed;
                    }
                    /** @template T */
                    trait Keeps {
                        /**
                         * @template U super T
                         * @param U $u
                         * @return U
                         */
                        public function keep(mixed $u): mixed { return $u; }
                    }
                    /** @extends Keeper<Cat> */
                    final class CatKeeper extends Keeper {
                        /** @use Keeps<Kitten> */
                        use Keeps;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.1',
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
            // parsing
            // an upper bound that is falsy as a string is still a bound
            'zeroUpperBoundOfFunction' => [
                'code' => '<?php
                    /**
                     * @template T of 0 success code
                     * @param T $n
                     * @return T
                     */
                    function pass(mixed $n): mixed { return $n; }
                    pass(1);',
                'error_message' => 'Argument 1 of pass expects 0, but 1 provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'zeroUpperBoundOfClass' => [
                'code' => '<?php
                    /** @template T of 0 success code */
                    final class ZeroBox {}
                    /** @param ZeroBox<1> $b */
                    function f(ZeroBox $b): void {}',
                'error_message' => 'Extended template param T of ZeroBox<1> expects type 0, type 1 given',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'missingLowerBound' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }',
                'error_message' => 'Missing lower bound after super for template T',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'missingSecondLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template T of Animal super */
                    final class Sink {}',
                'error_message' => 'Missing lower bound after super',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'repeatedLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template T super Cat super Kitten */
                    final class Sink {}',
                'error_message' => 'Repeated super clause',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'functionVarianceTagDeclaresNoTemplate' => [
                'code' => '<?php
                    /**
                     * @template-covariant T
                     * @param T $v
                     * @return T
                     */
                    function keep(mixed $v): mixed { return $v; }',
                'error_message' => 'UndefinedDocblockClass',
                'error_levels' => [],
                'php_version' => '8.1',
            ],

            // invalid declarations
            'undefinedLowerBound' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T super UndefinedClass */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                    }',
                'error_message' => 'UndefinedDocblockClass',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'siblingLowerBoundIsNotSupported' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template A
                     * @template T super A
                     */
                    final class PairSink {
                        /** @param T $value */
                        public function put(mixed $value): void {}
                    }',
                'error_message' => 'Lower bound of template T references template A of the same declaration, which is'
                    . ' not supported',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'functionSiblingLowerBoundIsNotSupported' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super U
                     * @template U super Cat
                     * @return list<T>
                     */
                    function makeForward(): array { return []; }',
                'error_message' => 'Lower bound of template T references template U of the same declaration, which is'
                    . ' not supported',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'selfLowerBoundIsNotSupported' => [
                'code' => self::ANIMALS . '
                    /** @template T super T */
                    final class Sink {
                        /** @param T $v */
                        public function put(mixed $v): void {}
                        public function fill(): void { $this->put(new Cat()); }
                    }',
                'error_message' => 'Lower bound of template T references template T of the same declaration, which is'
                    . ' not supported',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'upperBoundNamingASiblingOfAFlooredTemplateIsNotSupported' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template U
                     * @template T of U super Cat
                     */
                    final class Pair {}',
                'error_message' => 'Upper bound of template T, which has a lower bound, references template U of the'
                    . ' same declaration, which is not supported',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'contravariantClassTemplateInMethodLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template-contravariant T */
                    final class Sink {
                        /**
                         * @template U super T
                         * @param U $u
                         */
                        public function put(mixed $u): void {}
                    }',
                'error_message' => 'Template param T of Sink is marked contravariant and cannot be used here',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nestedCovariantClassTemplateInMethodLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template-covariant T */
                    interface Source {
                        /**
                         * @template U super callable(T): void
                         * @param U $u
                         * @return U
                         */
                        public function widen(mixed $u): mixed;
                    }',
                'error_message' => 'Template param T of Source is marked covariant and cannot be used here',
                'error_levels' => [],
                'php_version' => '8.1',
            ],

            // explicit type arguments
            'nullableUpperIsNoNullLowerBound' => [
                'code' => '<?php
                    final class Cat {}
                    /** @template T super null */
                    class NullableSink {}
                    /**
                     * @template U of Cat|null
                     * @extends NullableSink<U>
                     */
                    final class NullableChild extends NullableSink {}',
                'error_message' => 'expects a supertype of null',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'arrayKeyUpperIsNoArrayKeyLowerBound' => [
                'code' => '<?php
                    /** @template T super array-key */
                    class KeySink {}
                    /**
                     * @template U of array-key
                     * @extends KeySink<U>
                     */
                    final class KeysChild extends KeySink {}',
                'error_message' => 'expects a supertype of array-key',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'floatIsNoSupertypeOfIntLowerBound' => [
                'code' => '<?php
                    /** @template T super int */
                    final class Sink {}
                    /** @param Sink<float> $s */
                    function f(Sink $s): void {}',
                'error_message' => 'expects a supertype of int, type float given',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'strictProofIsRecursive' => [
                'code' => '<?php
                    /** @template T super list<int> */
                    final class ListSink {}
                    /** @param ListSink<list<float>> $s */
                    function f(ListSink $s): void {}',
                'error_message' => 'expects a supertype of list<int>, type list<float> given',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'strictProofRespectsIntersections' => [
                'code' => self::ANIMALS . '
                    /** @template T super Cat */
                    final class Sink {}
                    /**
                     * @template U super Cat
                     * @param Sink<U&Countable> $s
                     */
                    function f(Sink $s): void {}',
                'error_message' => 'expects a supertype of Cat',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'recordLowerBoundIsCheckedByKey' => [
                'code' => '<?php
                    /** @template T super array{a: int, b: float} */
                    final class RecordSink {}
                    /** @param RecordSink<array{a: float, b: int|float}> $sink */
                    function badRecord(RecordSink $sink): void {}',
                'error_message' => 'expects a supertype of array{a: int, b: float}, type',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'iterableLowerBoundIsStrict' => [
                'code' => '<?php
                    /** @template T super iterable<int> */
                    final class IterSink {}
                    /** @param IterSink<iterable<float>> $sink */
                    function badIterable(IterSink $sink): void {}',
                'error_message' => 'expects a supertype of iterable<mixed, int>, type',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'stringIsNoSupertypeOfAStringableLowerBound' => [
                'code' => '<?php
                    final class Stringy {
                        public function __toString(): string { return "x"; }
                    }
                    /** @template T super Stringy */
                    final class Cell {}
                    /** @param Cell<string> $cell */
                    function f(Cell $cell): void {}',
                'error_message' => 'expects a supertype of Stringy, type string given',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'objectWithToStringIsNoStringInAStrictProof' => [
                'code' => '<?php
                    declare(strict_types=1);
                    /**
                     * @template T super string
                     * @param T $v
                     * @return T
                     */
                    function keep(mixed $v): mixed { return $v; }
                    function takeString(string $s): void {}
                    function process(object $x): void {
                        if (method_exists($x, "__toString")) {
                            takeString(keep($x));
                        }
                    }',
                'error_message' => 'PossiblyInvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateWithoutLowerBoundRejectedForClassStringLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template T super class-string<Cat> */
                    interface Base {}

                    /**
                     * @template T of Animal
                     * @extends Base<class-string<T>>
                     */
                    interface Child extends Base {}',
                'error_message' => 'InvalidTemplateParam',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateWithNarrowerLowerBoundRejectedForClassStringLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template T super class-string<Animal> */
                    interface Base {}

                    /**
                     * @template T of object super Cat
                     * @extends Base<class-string<T>>
                     */
                    interface Child extends Base {}',
                'error_message' => 'InvalidTemplateParam',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateUnrelatedTemplateRejectedForClassStringLowerBound' => [
                'code' => '<?php
                    /** @template T */
                    final class Box {}

                    /** @template A of object */
                    interface Base {
                        /**
                         * @template B super class-string<A>
                         * @param Box<B> $v
                         */
                        public function put(Box $v): void;
                    }

                    /**
                     * @template T of object
                     * @template U of object
                     * @param Base<U> $base
                     * @param Box<class-string<T>> $box
                     */
                    function pass(Base $base, Box $box): void {
                        $base->put($box);
                    }',
                'error_message' => 'InvalidArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateInterfaceStringRejectedForClassStringLowerBound' => [
                'code' => '<?php
                    interface Marker {}

                    /** @template T super class-string<Marker> */
                    interface Base {}

                    /**
                     * @template T of object super Marker
                     * @extends Base<interface-string<T>>
                     */
                    interface Child extends Base {}',
                'error_message' => 'InvalidTemplateParam',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateEnumStringRejectedForClassStringLowerBound' => [
                'code' => '<?php
                    enum Suit { case Hearts; }

                    /** @template T super class-string<Suit> */
                    interface Base {}

                    /**
                     * @template T of object super Suit
                     * @extends Base<enum-string<T>>
                     */
                    interface Child extends Base {}',
                'error_message' => 'InvalidTemplateParam',
                'error_levels' => [],
                'php_version' => '8.1',
            ],

            // bodies
            'valueLacksMethodsOfLowerBound' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /**
                     * @template T of Animal super Cat
                     * @param T $v
                     */
                    function f(mixed $v): void {
                        $v->meow();
                    }',
                'error_message' => 'Animal::meow does not exist',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'starRejectsInt' => [
                'code' => self::ANIMAL_SINK . '

                    /** @param Sink<*> $s */
                    function f(Sink $s): void {
                        $s->put(1);
                    }',
                'error_message' => 'Argument 1 of Sink::put expects',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'covariantAnimalRejectsAnimal' => [
                'code' => self::ANIMAL_SINK . '

                    /** @param Sink<covariant Animal> $s */
                    function f(Sink $s): void {
                        $s->put(new Animal());
                    }',
                'error_message' => 'Argument 1 of Sink::put expects',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nullFloorOnlyForTopLevelTemplate' => [
                'code' => '<?php
                    /** @template T super null */
                    final class NSink {
                        /** @param list<T> $l */
                        public function putAll(array $l): void {}
                        public function x(): void { $this->putAll(null); }
                    }',
                'error_message' => 'NullArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateBodyRejectsUnrelatedClassLiteral' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T of Animal super Cat
                     * @return class-string<T>
                     */
                    function fromLiteral(): string {
                        return stdClass::class;
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateBodyRejectsSuperClassGetClass' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T of object super Cat
                     * @return class-string<T>
                     */
                    function fromGetClass(Animal $animal): string {
                        return get_class($animal);
                    }',
                'error_message' => 'LessSpecificReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'classStringOfTemplateBodyRejectsClassLiteralForInterfaceString' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T of object super Cat
                     * @return interface-string<T>
                     */
                    function fromLiteral(): string {
                        return Cat::class;
                    }',
                'error_message' => 'InvalidReturnStatement',
                'error_levels' => [],
                'php_version' => '8.1',
            ],

            // inference
            'invariantArgumentBelowLowerBound' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function set(mixed $v): void {}
                    }

                    /**
                     * @template T super Cat
                     * @param Box<T> $b
                     */
                    function fill(Box $b): void {}

                    /** @param Box<int> $b */
                    function callFill(Box $b): void {
                        fill($b);
                    }',
                'error_message' => 'int does not contain its lower bound Cat',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callableOfInt' => [
                'code' => self::ANIMAL_HIERARCHY . '

                    /**
                     * @template T super Cat
                     * @param callable(T): void $f
                     */
                    function each(callable $f): void {}

                    each(function (int $i): void {});',
                'error_message' => 'int does not contain its lower bound Cat',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            // the type of a callback restricts its template from above, as a parameter type does
            'callbackUpperBoundMustContainLowerBound' => [
                'code' => '<?php
                    /**
                     * @template T super Stringable
                     * @param callable(T): void $f
                     */
                    function each(callable $f): void {}

                    each(function (string $s): void {});',
                'error_message' => 'string does not contain its lower bound Stringable',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            // the call of a closure of a function with a lower bound may give the lower bound: its result is the bound
            'firstClassCallableResultIsItsBound' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super Cat
                     * @param T $v
                     * @return T
                     */
                    function keep(mixed $v): mixed { return new Cat(); }
                    function takeInt(int $i): void {}
                    takeInt(keep(...)(1));',
                'error_message' => 'MixedArgument',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'callableArrayJoinsLowerBound' => [
                'code' => self::ANIMALS . '
                    final class H {
                        /**
                         * @template T super Cat
                         * @param T $v
                         * @return T
                         */
                        public static function orCat(mixed $v): mixed { return $v; }
                    }
                    /** @param callable(int): int $f */
                    function run(callable $f): void {}
                    run([H::class, "orCat"]);',
                'error_message' => 'expects callable[impure](int):int, but callable[impure](Cat|int):(Cat|int) provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invariantParameterOfCallableArray' => [
                'code' => self::ANIMALS . '
                    /** @template E */
                    final class Box {
                        /** @param E $v */
                        public function __construct(public mixed $v) {}
                    }
                    final class Filler {
                        /**
                         * @template T super Cat
                         * @param Box<T> $b
                         */
                        public static function fill(Box $b): void { $b->v = new Cat(); }
                    }
                    /** @param callable(Box<int>): void $c */
                    function run(callable $c): void { $c(new Box(1)); }
                    run([Filler::class, "fill"]);',
                'error_message' => 'expects callable[impure](Box<int>):void, but callable[impure](Box<Cat|int>):void provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invariantParameterOfCallableString' => [
                'code' => self::ANIMALS . '
                    /** @template E */
                    final class Box {
                        /** @param E $v */
                        public function __construct(public mixed $v) {}
                    }
                    final class Filler {
                        /**
                         * @template T super Cat
                         * @param Box<T> $b
                         */
                        public static function fill(Box $b): void { $b->v = new Cat(); }
                    }
                    /** @param callable(Box<int>): void $c */
                    function run(callable $c): void { $c(new Box(1)); }
                    run("Filler::fill");',
                'error_message' => 'expects callable[impure](Box<int>):void, but callable[impure](Box<Cat|int>):void provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'invariantParameterOfFirstClassCallable' => [
                'code' => self::ANIMALS . '
                    /** @template E */
                    final class Box {
                        /** @param E $v */
                        public function __construct(public mixed $v) {}
                    }
                    final class Filler {
                        /**
                         * @template T super Cat
                         * @param Box<T> $b
                         */
                        public static function fill(Box $b): void { $b->v = new Cat(); }
                    }
                    /** @param callable(Box<int>): void $c */
                    function run(callable $c): void { $c(new Box(1)); }
                    run(Filler::fill(...));',
                'error_message' => 'expects callable[impure](Box<int>):void, but Closure[impure](Box<Cat|int>):void provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            // a literal argument of a template with a lower bound is checked as any other
            'literalArgumentOfFlooredTemplateIsNotTheTemplate' => [
                'code' => '<?php
                    /** @template E */
                    final class Box {
                        /** @param E $v */
                        public function __construct(public mixed $v) {}
                    }
                    /** @template T super int */
                    final class Mut {
                        /**
                         * @param Box<1> $one
                         * @return Box<T>
                         */
                        public function alias(Box $one): Box { return $one; }
                    }',
                'error_message' => "does not match the declared return type 'Box<T:Mut as mixed>' for Mut::alias",
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'undefinedConstantInLowerBound' => [
                'code' => '<?php
                    final class Known { public const A = 1; }
                    /** @template T super Known::MISSING */
                    function f(): void {}',
                'error_message' => 'UndefinedConstant',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'staticOfAnotherClassIsNotTheStaticLowerBound' => [
                'code' => '<?php
                    class Other {
                        /** @param Closure(static): void $f */
                        public function tap(Closure $f): void { $f($this); }
                    }
                    class Sink {
                        /**
                         * @template T super static
                         * @param callable(T): void $f
                         */
                        public function run(callable $f, Other $o): void {
                            $f($this);
                            $o->tap(function ($g) use ($f): void { $f($g); });
                        }
                    }',
                'error_message' => 'Argument 1 expects T:fn-sink::run as mixed, but Other&static provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'staticOfAnotherClassIsNotTheStaticLowerBoundOfATrait' => [
                'code' => '<?php
                    class Other {
                        /** @param Closure(static): void $f */
                        public function tap(Closure $f): void { $f($this); }
                    }
                    trait Runs {
                        /**
                         * @template T super static
                         * @param callable(T): void $f
                         */
                        public function run(callable $f, Other $o): void {
                            $f($this);
                            $o->tap(function ($g) use ($f): void { $f($g); });
                        }
                    }
                    class Sink { use Runs; }',
                'error_message' => 'Argument 1 expects T:fn-runs::run as mixed, but Other&static provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nestedUndefinedClassInLowerBound' => [
                'code' => '<?php
                    /**
                     * @template T super list<Nope>
                     * @param T $v
                     */
                    function f(mixed $v): void {}',
                'error_message' => 'UndefinedDocblockClass',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            // a template without a lower bound keeps what the arguments, unpacked ones included, give it
            'floorlessTemplateOfUnpackedArgument' => [
                'code' => '<?php
                    /**
                     * @template T
                     * @param callable(T): void $cb
                     * @param T ...$rest
                     */
                    function each(callable $cb, mixed ...$rest): void { foreach ($rest as $r) { $cb($r); } }
                    each(function (int $x): void {}, 1, ...["s"]);',
                'error_message' => 'Type \'s\'|1 should be a subtype of 1',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'defaultDoesNotBypassFloorOfCallback' => [
                'code' => self::ANIMALS . '
                    /**
                     * @template T super Cat = Animal
                     * @param callable(T): void $f
                     * @return list<T>
                     */
                    function withDefault(callable $f): array { return []; }
                    withDefault(function (Dog $d): void {});',
                'error_message' => 'Dog does not contain its lower bound Cat',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'pinThroughTypeVariableRecordsFloor' => [
                'code' => self::ANIMALS . '
                    final class Purr { public function purr(): void {} }
                    /** @template T */
                    final class Box {
                        /** @param T $v */
                        public function __construct(public mixed $v) {}
                    }
                    /**
                     * @template T super Cat
                     * @param Box<T> $b
                     */
                    function fillF(Box $b): void { $b->v = new Cat(); }
                    function r4(): void {
                        $b = new Box(new Purr());
                        fillF($b);
                        $b->v->purr();
                    }',
                'error_message' => 'Cat::purr does not exist',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            // a lower bound contains an argument only when no type variable of the argument has to be constrained
            'typeVariableInsideArgumentIsNoProof' => [
                'code' => '<?php
                    /** @template E */
                    final class Box {
                        /** @param E $v */
                        public function __construct(public mixed $v) {}
                    }
                    /**
                     * @template T super Box<DateTimeImmutable>
                     * @param T $x
                     * @return T
                     */
                    function keep(mixed $x): mixed { return $x; }
                    $b = keep(new Box(new stdClass()));
                    $b->v->format("Y");',
                'error_message' => 'PossiblyUndefinedMethod',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'nestedClassTemplateInLowerBoundIsTheReceiversArgument' => [
                'code' => '<?php
                    /** @template E */
                    final class Box {
                        /** @param E $v */
                        public function __construct(private mixed $v) {}
                        /**
                         * @template U super list<E>
                         * @return U
                         */
                        public function values(): mixed { return [$this->v]; }
                        /**
                         * @param Box<string> $other
                         * @return E
                         */
                        public function take(Box $other): mixed { return $other->values()[0]; }
                    }',
                'error_message' => 'The inferred type \'string\' does not match the declared return type \'E:Box as mixed\' for Box::take',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'methodCallbackBelowLowerBound' => [
                'code' => self::ANIMALS . '
                    final class Each {
                        /**
                         * @template T super Cat
                         * @param T $v
                         * @param callable(T): void $cb
                         */
                        public function each(mixed $v, callable $cb): void { $cb(new Cat()); }
                    }
                    (new Each())->each(1, function (int $i): void {});',
                'error_message' => 'expects callable[impure](1|Cat):void, but Closure[pure](int):void provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'narrowedTemplateDoesNotTakeItsLowerBound' => [
                'code' => '<?php
                    /**
                     * @template V super int
                     * @param V $x
                     * @return V
                     */
                    function give(mixed $x): mixed { return 1; }
                    /**
                     * @template T super int
                     * @param T $x
                     */
                    function f(mixed $x): void {
                        if (is_string($x)) { echo strlen(give($x)); }
                    }',
                'error_message' => 'as string)|int provided',
                'error_levels' => [],
                'php_version' => '8.1',
            ],

            // construction
            'constructorInvariantArgumentBelowLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template T */
                    final class Box {
                        /** @param T $value */
                        public function __construct(public mixed $value) {}
                    }
                    /** @template T super Cat */
                    final class Holder {
                        /** @param Box<T> $box */
                        public function __construct(public Box $box) {}
                    }
                    /** @param Box<int> $box */
                    function pinned(Box $box): void {
                        new Holder($box);
                    }',
                'error_message' => 'int does not contain its lower bound Cat',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'contravariantConstructorCallbackBelowLowerBound' => [
                'code' => self::ANIMALS . '
                    /** @template-contravariant T super Cat */
                    final class ContraHolder {
                        /** @param callable(T): void $f */
                        public function __construct(callable $f) {}
                    }
                    new ContraHolder(function (int $i): void {});',
                'error_message' => 'int does not contain its lower bound Cat',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'constructorTemplateAboveTheJoinedClassTemplate' => [
                'code' => self::ANIMALS . '
                    /** @template T super Cat */
                    final class Runner {
                        /**
                         * @template U super T
                         * @param T $x
                         * @param callable(U): void $f
                         */
                        public function __construct(mixed $x, callable $f) { $f(new Cat()); }
                    }
                    new Runner(1, function (int $i): void {});',
                'error_message' => 'int does not contain its lower bound 1|Cat',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'inheritedConstructorTemplateAboveTheJoinedClassTemplate' => [
                'code' => self::ANIMALS . '
                    /** @template V */
                    class Base {
                        /**
                         * @template U super V
                         * @param V $x
                         * @param callable(U): void $f
                         */
                        public function __construct(mixed $x, callable $f) { $f($x); }
                    }
                    /**
                     * @template W super Cat
                     * @extends Base<W>
                     */
                    final class Child extends Base {}
                    new Child(1, function (int $i): void {});',
                'error_message' => 'int does not contain its lower bound 1|Cat',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'constructorlessNewWithDefaultKeepsFloor' => [
                'code' => self::ANIMALS . '
                    final class Puppy extends Animal { public function bark(): void {} }
                    /** @template T super Cat = Animal */
                    final class Bag {
                        /** @var list<T> */
                        private array $items = [];
                        /** @param T $v */
                        public function add(mixed $v): void { $this->items[] = $v; }
                        public function addCat(): void { $this->items[] = new Cat(); }
                        /** @return list<T> */
                        public function all(): array { return $this->items; }
                    }
                    function bag(): void {
                        $bag = new Bag();
                        $bag->addCat();
                        $bag->add(new Puppy());
                        foreach ($bag->all() as $x) { $x->bark(); }
                    }',
                'error_message' => 'Cat::bark does not exist',
                'error_levels' => [],
                'php_version' => '8.1',
            ],

            // overrides
            'overrideTemplateLowerBoundIsNotTheParentsBinding' => [
                'code' => self::ANIMALS . '
                    /** @template T */
                    abstract class BaseFactory {
                        /**
                         * @template U super T
                         * @param U $value
                         * @return U
                         */
                        abstract public function make(mixed $value): mixed;
                    }
                    /**
                     * @template V
                     * @extends BaseFactory<Cat>
                     */
                    final class GenericFactory extends BaseFactory {
                        /**
                         * @template U super V
                         * @param U $value
                         * @return U
                         */
                        public function make(mixed $value): mixed { return $value; }
                    }',
                'error_message' => 'is not within the lower bound Cat of the corresponding template of parent method',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'overrideAddsLowerBoundToCallbackTemplate' => [
                'code' => self::ANIMALS . '
                    class Runner {
                        /**
                         * @template T
                         * @param callable(T): void $f
                         */
                        public function run(callable $f): void {}
                    }
                    final class CatRunner extends Runner {
                        /**
                         * @template T super Cat
                         * @param callable(T): void $f
                         */
                        public function run(callable $f): void { $f(new Cat()); }
                    }',
                'error_message' => 'but the corresponding template of parent method Runner::run has no lower bound',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'overrideRaisesLowerBoundOfBoundClassTemplate' => [
                'code' => self::ANIMALS . '
                    /** @template T */
                    class Base {
                        /**
                         * @template I
                         * @template U super T
                         * @param I $i
                         * @param U $u
                         * @return U
                         */
                        public function keep(mixed $i, mixed $u): mixed { return $u; }
                    }
                    /** @extends Base<Kitten> */
                    final class KittenBase extends Base {
                        /**
                         * @template I
                         * @template V super Cat
                         * @param I $i
                         * @param V $u
                         * @return V
                         */
                        public function keep(mixed $i, mixed $u): mixed { return $u; }
                    }',
                'error_message' => 'Template V of method KittenBase::keep has the lower bound Cat, which is not within the lower bound Kitten',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'overrideOfATraitBindsSelfToTheClassUsingIt' => [
                'code' => '<?php
                    interface Contract {
                        /**
                         * @template T super Child
                         * @param callable(T): void $f
                         */
                        public function run(callable $f): void;
                    }
                    trait Runs {
                        /**
                         * @template T super self
                         * @param callable(T): void $f
                         */
                        public function run(callable $f): void {}
                    }
                    class Base { use Runs; }
                    final class Child extends Base implements Contract {}',
                'error_message' => 'has the lower bound Base, which is not within the lower bound Child',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
            'overrideOfAGenericStaticBindsTheParentsArguments' => [
                'code' => '<?php
                    /**
                     * @template X
                     * @template Y
                     */
                    abstract class Base {
                        /**
                         * @template U super static<int, string>
                         * @param callable(U): void $f
                         */
                        abstract public function run(callable $f): void;
                    }
                    /**
                     * @template A
                     * @template B
                     * @extends Base<B, A>
                     */
                    final class Same extends Base {
                        /**
                         * @template U super static<int, string>
                         * @param callable(U): void $f
                         */
                        public function run(callable $f): void {}
                    }',
                'error_message' => 'has the lower bound Same<int, string>, which is not within the lower bound Same<string, int> of',
                'error_levels' => [],
                'php_version' => '8.1',
            ],
        ];
    }
}
