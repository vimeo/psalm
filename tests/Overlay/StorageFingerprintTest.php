<?php

declare(strict_types=1);

namespace Psalm\Tests\Overlay;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psalm\Internal\Overlay\CalledFunctions;
use Psalm\Internal\Overlay\Pass;
use Psalm\Internal\Overlay\Strategy;
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\PluginRegistrationSocket;
use Psalm\Tests\TestCase;
use Psalm\Type\TaintKind;

use function str_contains;
use function str_replace;
use function substr;

/**
 * What an overlay changes for other files, from the scan storages before and after it
 */
final class StorageFingerprintTest extends TestCase
{
    private const ORIGINAL = <<<'PHP'
        <?php
        namespace App;

        class B
        {
            public const Y = 1;
        }

        class A
        {
            public const X = 1;

            public function foo(int $i = B::Y): int
            {
                $f = fn(int $j): int => $j;

                return $f($i);
            }
        }
        PHP;

    /**
     * @param list<string> $members
     */
    #[DataProvider('provideOverlays')]
    public function testClassification(string $overlay, string $strategy, array $members = []): void
    {
        $file_path = self::$src_dir_path . 'A.php';
        $this->addFile($file_path, self::ORIGINAL);

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFileToDeepScan($file_path);
        $codebase->scanFilesWithoutPopulating();

        $signatures = Pass::applyOverlays($this->project_analyzer, [$file_path => $overlay]);

        $this->assertSame([$strategy, $members], Pass::classify($signatures, []));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: list<string>}>
     * @psalm-pure
     */
    public static function provideOverlays(): iterable
    {
        yield 'positions only' => [
            "<?php\n// a comment that moves everything\n\n" . substr(self::ORIGINAL, 6),
            Strategy::BODY,
        ];

        yield 'a method body' => [
            str_replace('return $f($i);', 'return $f($i + 1);', self::ORIGINAL),
            Strategy::BODY,
        ];

        yield 'a closure moved inside a body' => [
            str_replace('$f = fn', "\n\n        \$f = fn", self::ORIGINAL),
            Strategy::BODY,
        ];

        yield 'the visibility of a method' => [
            str_replace('public function foo', 'protected function foo', self::ORIGINAL),
            Strategy::VISIBILITY,
            ['func app\a::foo', 'return app\a::foo'],
        ];

        yield 'a return type' => [
            str_replace('): int' . "\n", '): ?int' . "\n", self::ORIGINAL),
            Strategy::SIGNATURE,
        ];

        yield 'an interface' => [
            str_replace("class B\n", "class B implements \\Countable\n", self::ORIGINAL),
            Strategy::DECLARATIONS,
        ];

        yield 'a parameter default naming a constant of another class' => [
            str_replace('int $i = B::Y', 'int $i = 2', self::ORIGINAL),
            Strategy::SIGNATURE,
        ];

        yield 'an added method' => [
            str_replace('public const X = 1;', "public const X = 1;\n    public function bar(): void {}", self::ORIGINAL),
            Strategy::DECLARATIONS,
        ];

        yield 'a removed class' => [
            str_replace("class B\n{\n    public const Y = 1;\n}\n", '', self::ORIGINAL),
            Strategy::FRESH,
        ];

        yield 'the value of a class constant' => [
            str_replace('public const X = 1;', 'public const X = 2;', self::ORIGINAL),
            Strategy::FRESH,
        ];
    }

    /**
     * @param Strategy::* $strategy
     */
    #[TestWith(['/** @pii */ class C { /* moves what follows */ }', Strategy::BODY])]
    #[TestWith(['/** @none */ class C {}', Strategy::DECLARATIONS])]
    #[TestWith(['class C {}', Strategy::DECLARATIONS])]
    public function testPluginPropertyTaintSourcesArePartOfTheClass(string $overlay, string $strategy): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $handler = new class implements AfterClassLikeVisitInterface {
            #[Override]
            public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
            {
                $doc_comment = (string) $event->getStmt()->getDocComment()?->getText();

                if (str_contains($doc_comment, '@none')) {
                    $event->getStorage()->addPropertyReadTaintSource('email', 0);
                } elseif (str_contains($doc_comment, '@pii')) {
                    $event->getStorage()->addPropertyReadTaintSource('email', TaintKind::PII);
                }
            }
        };
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($handler::class);
        $codebase->config->initializePlugins($this->project_analyzer);

        $file_path = self::$src_dir_path . 'C.php';
        $this->addFile($file_path, '<?php /** @pii */ class C {}');
        $codebase->scanner->addFileToDeepScan($file_path);
        $codebase->scanFilesWithoutPopulating();

        $signatures = Pass::applyOverlays($this->project_analyzer, [$file_path => '<?php ' . $overlay]);

        $this->assertSame([$strategy, []], Pass::classify($signatures, []));
    }

    /**
     * @param array<string, string> $stubs
     */
    #[DataProvider('provideCalls')]
    public function testCallAddedToABody(
        string $call,
        string $strategy,
        string $other_file = '<?php',
        array $stubs = [],
    ): void {
        $file_path = self::$src_dir_path . 'A.php';
        $original = '<?php namespace App; class A {
            public function f(int $i, \DateTime $d, \DateInterval $v): int { return abs($i); }
        }';
        $this->addFile($file_path, $original);
        $this->addFile(self::$src_dir_path . 'functions.php', $other_file);
        foreach ($stubs as $stub => $contents) {
            $this->addStubFile(self::$src_dir_path . $stub, $contents);
        }

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFileToDeepScan($file_path);
        $codebase->scanFilesWithoutPopulating();

        $signatures = Pass::applyOverlays(
            $this->project_analyzer,
            [$file_path => str_replace('return abs', $call . '; return abs', $original)],
        );
        $codebase->config->visitStubFiles($codebase);
        $signatures = CalledFunctions::withoutUndeclared($signatures, CalledFunctions::getDeclared($codebase));

        $this->assertSame([$strategy, []], Pass::classify($signatures, []));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string, 3?: array<string, string>}>
     * @psalm-pure
     */
    public static function provideCalls(): iterable
    {
        $function = '<?php namespace App; function max(int $a, int $b): int { return $a + $b; }';

        yield 'a builtin called in a namespace' => ['max($i, 1)', Strategy::BODY];
        yield 'a function of the namespace named like a builtin' => ['max($i, 1)', Strategy::SIGNATURE, $function];
        yield 'a function a stub declares' => ['max($i, 1)', Strategy::SIGNATURE, '<?php', ['a.phpstub' => $function]];
        yield 'a function of this process' => ['\Amp\delay($i)', Strategy::SIGNATURE];
        yield 'a method called in a body' => ['$this->f($i, $d, $v)', Strategy::SIGNATURE];
        yield 'a builtin that writes its argument' => ['date_add($d, $v)', Strategy::SIGNATURE];
    }

    public function testFunctionOfAFileTheScanRegisteredGloballyNeedsAFreshProcess(): void
    {
        $file_path = self::$src_dir_path . 'functions.php';
        $this->addFile($file_path, '<?php function helper(int $i): int { return $i; }');

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFileToDeepScan($file_path);
        $codebase->scanFilesWithoutPopulating();

        $signatures = Pass::applyOverlays(
            $this->project_analyzer,
            [$file_path => '<?php function helper(int $i): string { return (string) $i; }'],
        );

        $this->assertSame([Strategy::SIGNATURE, []], Pass::classify($signatures, []));
        $this->assertSame([Strategy::FRESH, []], Pass::classify($signatures, [$file_path]));
    }

    public function testAClassNamedLikeAnAnonymousClassIsNotAPosition(): void
    {
        $file_path = self::$src_dir_path . 'A.php';
        $original = '<?php namespace App; class A { public function f(foo_php_1_2 $x): void {} }';
        $this->addFile($file_path, $original);

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFileToDeepScan($file_path);
        $codebase->scanFilesWithoutPopulating();

        $signatures = Pass::applyOverlays(
            $this->project_analyzer,
            [$file_path => str_replace('foo_php_1_2', 'foo_php_1_3', $original)],
        );

        $this->assertSame([Strategy::SIGNATURE, []], Pass::classify($signatures, []));
    }
}
