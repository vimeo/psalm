<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;
use Psalm\Tests\Traits\InvalidCodeAnalysisTestTrait;
use Psalm\Tests\Traits\ValidCodeAnalysisTestTrait;

use function array_filter;
use function array_map;
use function array_values;

use const DIRECTORY_SEPARATOR;

final class NamespaceTest extends TestCase
{
    use ValidCodeAnalysisTestTrait;
    use InvalidCodeAnalysisTestTrait;

    public function testWrongCasingOfAnImportedClassIsReportedAtTheUseStatement(): void
    {
        $this->testConfig->throw_exception = false;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            <<<'PHP'
                <?php
                namespace Lib {
                    final class Bar {}
                    final class Baz {}
                }

                namespace Foo {
                    use throwable;
                    use countable as cnt;
                    use Lib\{bar, Baz as qux};

                    /** @param Throwable $documented */
                    function a(Throwable $arg, $documented, Cnt $c, Bar $bar, Qux $q): ?Throwable {
                        echo $documented->getMessage(), \count($c), $bar::class, $q::class;

                        return $arg instanceof Throwable ? $arg : null;
                    }

                    function explicit(\exception $e): string {
                        return $e->getMessage();
                    }
                }
                PHP,
        );

        $this->analyzeFile($file_path, new Context(), false);

        self::assertSame(
            [
                '8: Class, interface or enum throwable has wrong casing',
                '9: Class, interface or enum countable has wrong casing',
                '10: Class, interface or enum Lib\bar has wrong casing',
                '19: Class, interface or enum exception has wrong casing',
            ],
            array_map(
                static fn(IssueData $issue): string => $issue->line_from . ': ' . $issue->message,
                array_values(array_filter(
                    IssueBuffer::getIssuesDataForFile($file_path),
                    static fn(IssueData $issue): bool => $issue->type === 'InvalidClass',
                )),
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
            'qualifiedNameStartingWithAClassKeywordIsNotTheKeyword' => [
                'code' => '<?php
                    namespace App\\Static {
                        final class Page
                        {
                            public const NAME = "page";

                            public function render(): string
                            {
                                return "rendered";
                            }
                        }
                    }

                    namespace App\\Parent {
                        final class Guardian
                        {
                            public function name(): string
                            {
                                return "guardian";
                            }
                        }
                    }

                    namespace App\\Self {
                        final class Portrait {}
                    }

                    namespace App {
                        class Base {}

                        final class Controller extends Base
                        {
                            public function handle(object $x): string
                            {
                                if ($x instanceof Static\\Page) {
                                    return $x->render();
                                }

                                if ($x instanceof Parent\\Guardian) {
                                    return $x->name();
                                }

                                return Static\\Page::NAME
                                    . (new Static\\Page())->render()
                                    . Static\\Page::class;
                            }

                            public function classConstant(): void
                            {
                                $name = Static\\Page::class;
                                /** @psalm-check-type-exact $name = \\App\\Static\\Page::class */;
                                echo $name;
                            }

                            public function typed(Static\\Page $page, Parent\\Guardian $guardian): Self\\Portrait
                            {
                                echo $page->render(), $guardian->name();

                                return new Self\\Portrait();
                            }

                            public function keywords(object $x): static
                            {
                                if ($x instanceof self || $x instanceof static) {
                                    return new static();
                                }

                                return $this;
                            }
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'unionOfQualifiedNamesStartingWithAClassKeywordHasNoDuplicate' => [
                'code' => '<?php
                    namespace App\\Static {
                        final class Page {}
                        final class Other {}
                    }

                    namespace App {
                        function f(Static\\Page|Static\\Other $x): void {
                            echo $x::class;
                        }

                        final class Holder {
                            public Static\\Page|Static\\Other|null $held = null;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'qualifiedConstantNamedLikeALiteralIsNotTheLiteral' => [
                'code' => '<?php
                    namespace App\\Null {
                        const VALUE = 1;
                    }

                    namespace App {
                        function assertedAgainst(?int $x): void {
                            if ($x === Null\\VALUE) {
                                /** @psalm-check-type-exact $x = 1 */;
                            }
                            if (Null\\VALUE === $x) {
                                /** @psalm-check-type-exact $x = 1 */;
                            }
                        }

                        function defaultValue(int $p = Null\\VALUE): void {
                            /** @psalm-check-type-exact $p = int */;
                            echo $p;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'relativeQualifiedConstantIsNotAGlobalOneOfTheSameName' => [
                'code' => '<?php
                    namespace Sub {
                        const BAR = "global-sub";
                    }

                    namespace App\\Sub {
                        const BAR = 1;
                    }

                    namespace App {
                        final class C
                        {
                            public const X = Sub\\BAR;
                        }

                        function f(): void {
                            $x = C::X;
                            /** @psalm-check-type-exact $x = 1 */;
                            echo $x;
                        }
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'emptyNamespace' => [
                'code' => '<?php
                    namespace A {
                        /** @return void */
                        function foo() {

                        }

                        class Bar {

                        }
                    }
                    namespace {
                        A\foo();
                        \A\foo();

                        (new A\Bar);
                    }',
            ],
            'constantReference' => [
                'code' => '<?php
                    namespace Aye\Bee {
                        const HELLO = "hello";
                    }
                    namespace Aye\Bee {
                        /** @return void */
                        function foo() {
                            echo \Aye\Bee\HELLO;
                        }

                        class Bar {
                            /** @return void */
                            public function foo() {
                                echo \Aye\Bee\HELLO;
                            }
                        }
                    }',
            ],
            'phpStormMetadataIsNotAnalysedAsCode' => [
                'code' => '<?php
                    namespace PHPSTORM_META {
                        override(\App\make(0), map(["" => "@"]));
                        exitPoint(\App\Response::send());
                    }

                    namespace App {
                        function make(string $class): string { return $class; }
                    }',
            ],
            'argvReference' => [
                'code' => '<?php
                    namespace Foo;

                    $a = $argv;
                    $b = $argc;',
            ],
            'argvReferenceInFunction' => [
                'code' => '<?php
                    namespace Foo;

                    function foo() : void {
                        global $argv;

                        $c = $argv;
                    }',
            ],
            'varsAreNotScoped' => [
                'code' => '<?php
                    namespace A {
                        $a = "1";
                    }
                    namespace B\C {
                        $bc = "2";
                    }
                    namespace {
                        echo $a . PHP_EOL;
                        echo $bc . PHP_EOL;
                    }
                ',
                'assertions' => [
                    '$a===' => "'1'",
                    '$bc===' => "'2'",
                ],
            ],
            'sameUseInSeparateNamespaceBlocks' => [
                'code' => '<?php
                    namespace A;

                    use B\Foo;
                    use function B\foo;
                    use const B\FOO;
                    use const B\foo;

                    namespace A;

                    use B\Foo;
                    use function B\foo;
                    use const B\FOO;',
            ],
            'namespaceRelativeNameInDocblock' => [
                'code' => '<?php
                    namespace App\Model\Sub {
                        final class Role {}
                    }

                    namespace App\Model {
                        use Vendor\Sub;

                        final class User {}

                        /**
                         * @param namespace\User $user
                         * @return Namespace\Sub\Role
                         */
                        function roleOf($user) {
                            return new namespace\Sub\Role();
                        }

                        $role = roleOf(new User());
                    }',
                'assertions' => [
                    '$role===' => 'App\Model\Sub\Role',
                ],
            ],
            'namespaceRelativeNameInDocblockOfGlobalNamespace' => [
                'code' => '<?php
                    namespace {
                        final class Logger {}

                        /** @return namespace\Logger */
                        function logger() {
                            return new Logger();
                        }

                        $logger = logger();
                    }',
                'assertions' => [
                    '$logger===' => 'Logger',
                ],
            ],
            'namespaceRelativeConstantWithANamespaceSegment' => [
                'code' => '<?php
                    namespace App\namespace {
                        const FLAG = 7;
                    }

                    namespace App {
                        const FLAG = "wrong";

                        final class Config {
                            const LIMIT = namespace\namespace\FLAG;
                        }

                        $flag = namespace\namespace\FLAG;
                        $limit = Config::LIMIT;
                    }',
                'assertions' => [
                    '$flag===' => '7',
                    '$limit===' => '7',
                ],
                'ignored_issues' => [],
                'php_version' => '8.0',
            ],
            'namespaceRelativeAttributeWithANamespaceSegment' => [
                'code' => '<?php
                    namespace Psalm\namespace {
                        #[\Attribute]
                        final class Deprecated {}
                    }

                    namespace Psalm {
                        #[namespace\namespace\Deprecated]
                        const LIMIT = 1;

                        echo LIMIT;
                    }',
                'assertions' => [],
                'ignored_issues' => [],
                'php_version' => '8.5',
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
            'instanceofAQualifiedNameStartingWithAClassKeywordIsAnUndefinedClass' => [
                'code' => '<?php
                    namespace App {
                        function f(object $x): void {
                            if ($x instanceof Static\\Missing) {
                                echo 1;
                            }
                        }
                    }',
                'error_message' => 'UndefinedClass - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:47 - Class, interface or enum named App\\Static\\Missing does not exist',
            ],
            'importedFunctionIsNotANamespace' => [
                'code' => '<?php
                    namespace Lib {
                        function foo(): void {}
                    }
                    namespace Lib\foo {
                        function bar(): void {}
                    }
                    namespace App {
                        use function Lib\foo;

                        foo();
                        foo\bar();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:12:25 - Function App\foo\bar does not exist',
            ],
            'callNamespacedFunctionFromEmptyNamespace' => [
                'code' => '<?php
                    namespace A {
                        /** @return void */
                        function foo() {

                        }
                    }
                    namespace {
                        foo();
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'namespaceRelativeDocblockPrefixWithoutAName' => [
                'code' => '<?php
                    /** @return namespace\ */
                    function f() {}',
                'error_message' => 'InvalidDocblock',
            ],
            'callRootFunctionFromNamespace' => [
                'code' => '<?php
                    namespace {
                        /** @return void */
                        function foo() {

                        }
                    }
                    namespace A {
                        \A\foo();
                    }',
                'error_message' => 'UndefinedFunction',
            ],
            'namespaceAfterPhpStormMetadataIsAnalysed' => [
                'code' => '<?php
                    namespace PHPSTORM_META {
                        override(\App\make(0), map(["" => "@"]));
                    }

                    namespace App {
                        missing();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:7:25',
            ],
            'callMissingImportedFunctionNamedLikeABuiltin' => [
                'code' => '<?php
                    namespace App;

                    use function Safe\json_encode;

                    echo json_encode([1]);',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:26 - Function Safe\json_encode does not exist',
            ],
            'callMissingFunctionImportedWithAnAliasNamedLikeABuiltin' => [
                'code' => '<?php
                    namespace App;

                    use function Other\helper as strlen;

                    echo strlen("abc");',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:6:26 - Function Other\helper does not exist',
            ],
            'callMissingImportedFunctionNamedLikeARootFunction' => [
                'code' => '<?php
                    namespace {
                        function foo(): void {}
                    }
                    namespace A {
                        use function Lib\foo;

                        foo();
                    }',
                'error_message' => 'UndefinedFunction - src' . DIRECTORY_SEPARATOR . 'somefile.php:8:25 - Function Lib\foo does not exist',
            ],
            'duplicateUseInNamespaceBlock' => [
                'code' => '<?php
                    namespace X;

                    use \stdClass;

                    namespace X;

                    use \stdClass;
                    use \stdClass;',
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:9:25 - '
                    . 'Cannot use stdClass as stdClass because the name is already in use',
            ],
            'duplicateUseAliasIsCaseInsensitive' => [
                'code' => '<?php
                    namespace X;

                    use A\Foo;
                    use B\foo;',
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:25 - '
                    . 'Cannot use B\foo as foo because the name is already in use',
            ],
            'duplicateFunctionUseInGroupUse' => [
                'code' => '<?php
                    namespace X;

                    use function A\foo;
                    use function B\{foo};',
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:5:37 - '
                    . 'Cannot use function B\foo as foo because the name is already in use',
            ],
            'duplicateConstUseInBracedNamespace' => [
                'code' => '<?php
                    namespace X {
                        use const A\FOO;
                        use const B\FOO as FOO;
                    }',
                'error_message' => 'ParseError - src' . DIRECTORY_SEPARATOR . 'somefile.php:4:35 - '
                    . 'Cannot use const B\FOO as FOO because the name is already in use',
            ],
        ];
    }
}
