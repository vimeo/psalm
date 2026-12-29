<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;

use function array_unique;
use function preg_match_all;
use function serialize;

/**
 * Which methods of a trait have nodes of their own in the taint graph for each class using it
 */
final class TraitMethodClassDependenceTest extends TestCase
{
    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->project_analyzer->trackTaintedInputs();
        $this->project_analyzer->getCodebase()->config->throw_exception = false;
    }

    /**
     * @param int $classes how many of the two classes have nodes of their own
     */
    #[DataProvider('providerTraits')]
    public function testClassesWithNodesOfTheirOwn(
        int $classes,
        string $trait,
        string $class = '{ use T; }',
        string $doc = '',
    ): void {
        $this->addFile('somefile.php', '<?php
            interface Shows {
                /** @param numeric-string $v */
                public static function show(string $v): string;
            }
            ' . $trait . '
            final class A { use T; }
            ' . $doc . '
            final class B ' . $class . '
        ');
        $this->analyzeFile('somefile.php', new Context());

        $graph = serialize($this->project_analyzer->getCodebase()->taint_flow_graph);

        $this->assertStringContainsString('somefile.php', $graph);
        preg_match_all('/ used by [0-9a-f]{8}/', $graph, $suffixes);
        $this->assertCount($classes, array_unique($suffixes[0]));
    }

    /**
     * @return iterable<string, array{0: int, 1: string, 2?: string, 3?: string}>
     * @psalm-pure
     */
    public static function providerTraits(): iterable
    {
        $use = '{ use T; }';
        $method = static fn(string $body): string
            => 'trait T { public static function show(string $v): string { $w = $v; ' . $body . ' } }';
        $helper = static fn(string $body): string
            => 'trait T {
                public static function show(string $v): string { return self::help($v); }
                private static function help(string $v): string { $w = $v; ' . $body . ' }
            }';

        yield 'usesNothingOfTheClass' => [0, $method('return trim($w);'), $use];
        yield 'instanceMethodWithoutThis' => [
            0,
            'trait T { public function show(string $v): string { return trim($v); } }',
            $use,
        ];
        yield 'callsAMethodOfTheTrait' => [0, $helper('return trim($w);'), $use];
        yield 'methodsCallingEachOther' => [0, $helper('return $w === "" ? $w : self::show($w);'), $use];

        yield 'property' => [2, $method('return $w . self::$p;'), '{ use T; public static int $p = 1; }'];
        yield 'constant' => [2, $method('return $w . self::P;'), '{ use T; const P = 1; }'];
        yield 'this' => [
            2,
            'trait T { public function show(string $v): string { return $v . $this->p; } }',
            '{ use T; public int $p = 1; }',
        ];
        yield 'thisInAClosure' => [
            2,
            'trait T { public function show(string $v): string { return (fn() => $v . $this->p)(); } }',
            '{ use T; public int $p = 1; }',
        ];
        yield 'lateStaticCall' => [
            2,
            'trait T {
                public static function show(string $v): string { return static::help($v); }
                public static function help(string $v): string { return static::class . $v; }
            }',
            $use,
        ];
        yield 'nameOfTheClass' => [2, $method('return $w . self::class;'), $use];
        yield 'classConstant' => [2, $method('return $w . __CLASS__;'), $use];
        yield 'getCalledClass' => [2, $method('return $w . get_called_class();'), $use];
        yield 'getCalledClassImportedUnderAnotherName' => [
            2,
            'use function get_called_class as gcc; ' . $method('return $w . gcc();'),
        ];
        yield 'callableString' => [
            2,
            $method('return implode("", array_map("self::help", [$w]));'),
            '{ use T; public static function help(string $v): string { return $v; } }',
        ];
        yield 'include' => [2, $method('include "other.php"; return $w;'), $use];
        yield 'docblockOfAVariable' => [2, $method('/** @var self::P */ $x = $w; return $x;'), $use];
        yield 'nativeType' => [
            2,
            'trait T { public static function show(string $v): ?self { echo trim($v); return null; } }',
            $use,
        ];
        yield 'templateOfTheTrait' => [
            2,
            '/** @template P */ trait T {
                /** @param P $v */
                public static function show($v): string { return trim((string) $v); }
            }',
            '{ /** @use T<int> */ use T; }',
        ];
        yield 'typeAliasOfTheTrait' => [
            2,
            '/** @psalm-type P = self::P */ trait T {
                /** @param P $v */
                public static function show($v): string { return trim((string) $v); }
            }',
            '{ use T; const P = 1; }',
        ];

        // only the class concerned has nodes of its own
        yield 'documentedByAnInterface' => [1, $method('return trim($w);'), 'implements Shows ' . $use];
        yield 'suppressionOfTheClass' => [
            1,
            $method('return trim($w);'),
            $use,
            '/** @psalm-suppress TaintedInput */',
        ];
        // all the classes only running from the command line share theirs
        yield 'cliOnlyClasses' => [
            1,
            $method('return trim($w);') . ' /** @psalm-cli-only */ final class C { use T; }',
            $use,
            '/** @psalm-cli-only */',
        ];
        yield 'calledMethodRedeclaredByTheClass' => [
            1,
            $helper('return trim($w);'),
            '{ use T; private static function help(string $v): string { return "b"; } }',
        ];

        yield 'calledMethodReplacedByAnotherOneOfTheTrait' => [
            1,
            'trait U { private static function help(string $v): string { return $v; } }
            trait T {
                public static function show(string $v): string { return self::help($v); }
                private static function help(string $v): string { return trim($v); }
                private static function other(string $v): string { return "b"; }
            }',
            '{ use T, U { T::other as help; U::help insteadof T; T::help insteadof U; } }',
        ];

        yield 'calledMethodUsesTheClass' => [2, $helper('return $w . self::class;'), $use];
        yield 'calledMethodOfTheClass' => [
            2,
            'trait T {
                public static function show(string $v): string { return self::help($v); }
                abstract private static function help(string $v): string;
            }',
            '{ use T; private static function help(string $v): string { return "b"; } }',
        ];
    }
}
