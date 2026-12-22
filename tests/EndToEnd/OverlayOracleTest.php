<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Config;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Overlay\IssueDiff;
use Psalm\Internal\Overlay\Strategy;
use Psalm\Internal\VersionUtils;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

use function array_map;
use function count;
use function define;
use function defined;
use function explode;
use function function_exists;
use function json_decode;
use function json_encode;
use function ksort;
use function preg_match;
use function realpath;
use function sort;
use function str_replace;
use function substr_count;
use function sys_get_temp_dir;
use function trim;
use function uniqid;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

/**
 * `psalm --overlay` reports what a run with the change on disk reports and a run without it does not
 *
 * @psalm-import-type IssueArray from IssueDiff
 */
final class OverlayOracleTest extends TestCase
{
    use PsalmRunnerTrait;

    private const PROJECT = [
        'composer.json' => '{"autoload": {"psr-4": {"Shop\\\\": "src/"}, "files": ["src/functions.php"]}}',
        'psalm.xml' => '<psalm errorLevel="1" cacheDirectory="cache" findUnusedCode="false" runTaintAnalysis="false">
            <projectFiles><directory name="src" /></projectFiles>
            <extraFiles><directory name="lib" /></extraFiles>
        </psalm>',
        'src/functions.php' => '<?php
            namespace Shop;
            function label(int $id): string { return "no. " . (string) $id; }',
        'src/Price.php' => '<?php
            namespace Shop;
            final class Price {
                public const MIN = 1;
                public function __construct(private int $cents) {}
                public function cents(): int { return $this->cents; }
            }',
        'src/Cart.php' => '<?php
            namespace Shop;
            final class Cart {
                /** @return positive-int */
                public function quantity(): int { return 1; }
                /** @return 1 */
                public function minimum(): int { return Price::MIN; }
                public function total(Price $price): int { return $price->cents(); }
                public function label(): string { return label(2); }
            }',

        // Consumer.php gets a Thing from Maker.php and does not name it
        'src/Named.php' => '<?php namespace Shop; interface Named {}',
        'src/Thing.php' => '<?php namespace Shop; final class Thing implements Named {}',
        'src/Maker.php' => '<?php
            namespace Shop;
            final class Maker { public static function make(): Thing { return new Thing(); } }',
        'src/Consumer.php' => '<?php
            namespace Shop;
            final class Consumer { public function get(): Named { return Maker::make(); } }',

        // what other files have since they were scanned
        'src/Flags.php' => '<?php
            namespace Shop;
            final class Flags { /** @return 0|1|2|3 */ public function get(): int { return 0; } }',
        'src/Report.php' => '<?php
            namespace Shop;
            final class Report { public function f(Flags $flags): bool { return $flags->get() === 1; } }',
        // scanned before the file that uses it
        'src/Base.php' => '<?php namespace Shop; const BASE = 1;',
        'src/Rates.php' => '<?php
            namespace Shop;
            final class Rates {
                public const FULL = \Shop\BASE;
                /** @return 1 */
                public function full(): int { return self::FULL; }
            }',
        'src/Shape.php' => '<?php
            namespace Shop;
            abstract class Shape { public function sides(): int { return 0; } }',
        'src/aliases.php' => '<?php class_alias(\Shop\Shape::class, "Shop\Figure");',
        'src/Area.php' => '<?php
            namespace Shop;
            final class Area { public function f(Figure $figure): int { return $figure->sides(); } }',
        'src/Factory.php' => '<?php
            namespace Shop;
            final class Factory {
                public function name(): string { return "one"; }
                public function make(): Shape {
                    return new class extends Shape { #[\Override] public function sides(): int { return 3; } };
                }
            }',

        // files with issues
        'src/Text.php' => '<?php
            namespace Shop;
            final class Text { public function __toString(): string { return ""; } }',
        'src/Cast.php' => '<?php
            namespace Shop;
            final class Cast { public function f(bool $b): string { return $b ? new Text() : "/foo"; } }',
        'src/Sized.php' => '<?php
            namespace Shop;
            trait Sized { public function size(): int { return strlen($this->value()); } }',
        'src/First.php' => '<?php
            namespace Shop;
            final class First { use Sized; public function value(): int { return 1; } }',
        'src/Second.php' => '<?php
            namespace Shop;
            final class Second { use Sized; public function value(): string { return ""; } }',
        'src/Twice.php' => '<?php namespace Shop; final class Twice {}',
        'src/TwiceToo.php' => '<?php namespace Shop; final class Twice {}',
        'lib/Vendor.php' => '<?php
            namespace Lib;
            class Vendor { /** @return Missing */ public function get() { return $GLOBALS["x"]; } }',
        'src/Calls.php' => '<?php
            namespace Shop;
            final class Calls { public function f(\Lib\Vendor $v): void { $v->get(); } }',
        'src/CallsToo.php' => '<?php
            namespace Shop;
            final class CallsToo { public function f(\Lib\Vendor $v): void { /* no call */ } }',
    ];

    private static string $project = '';

    /** @var list<IssueArray> */
    private static array $issues_before = [];

    #[Override]
    public static function setUpBeforeClass(): void
    {
        if (!defined('PSALM_VERSION')) {
            define('PSALM_VERSION', VersionUtils::getPsalmVersion());
        }

        $filesystem = new Filesystem();
        $directory = sys_get_temp_dir() . '/' . uniqid('psalm-overlay-oracle-');
        foreach (self::PROJECT as $file => $contents) {
            $filesystem->dumpFile($directory . '/' . $file, $contents);
        }
        self::$project = (string) realpath($directory);

        self::newProcess(['composer', 'dump-autoload', '--quiet'], self::$project)->mustRun();
        self::psalm(['--record-references'], 2);
        self::$issues_before = self::analyze();
        self::assertSame([
            'DuplicateClass src/TwiceToo.php:1',
            'ImplicitToStringCast src/Cast.php:3',
            'InvalidScalarArgument src/Sized.php:3',
            'UndefinedDocblockClass src/Calls.php:3',
        ], self::describe(self::$issues_before));
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        (new Filesystem())->remove(self::$project);
    }

    /** @param list<string> $new_issues */
    #[DataProvider('provideChanges')]
    public function testAnswerIsTheDifferenceOfTwoRuns(
        string $file,
        string $search,
        string $replace,
        string $strategy,
        array $new_issues,
    ): void {
        $path = self::$project . '/' . $file;
        $original = self::PROJECT[$file];
        $this->assertSame(1, substr_count($original, $search));
        $changed = str_replace($search, $replace, $original);

        $filesystem = new Filesystem();
        $filesystem->dumpFile(self::$project . '/changed', $changed);
        $process = self::psalm(['--overlay=' . $file . '=changed', '--output-format=json'], $new_issues ? 2 : 0);
        /** @var array{new_issues: list<IssueArray>} $answer */
        $answer = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        $filesystem->dumpFile($path, $changed);
        try {
            $issues_after = self::analyze();
        } finally {
            $filesystem->dumpFile($path, $original);
        }
        $difference = IssueDiff::getNewIssues(
            self::$issues_before,
            $issues_after,
            [(string) realpath($path) => [$original, $changed]],
            [],
            Config::loadFromXMLFile(self::$project . '/psalm.xml', self::$project),
        );

        $this->assertSame($new_issues, self::describe($difference), 'The real runs');
        $this->assertSame($new_issues, self::describe($answer['new_issues']), 'The overlay analysis');
        // the last one: a fresh process prints its own before the process that started it
        preg_match('/.*\{"strategy":"([^"]+)"/s', $process->getErrorOutput(), $matches);
        $this->assertSame($strategy, $matches[1] ?? null);
    }

    public function testAServerGivesTheSameAnswers(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('The server needs pcntl and posix');
        }

        $input = new InputStream();
        $expected = [];
        foreach (self::provideChanges() as $name => [$file, $search, $replace, , $new_issues]) {
            $overlay = ['path' => $file, 'contents' => str_replace($search, $replace, self::PROJECT[$file])];
            $input->write(json_encode([
                'jsonrpc' => '2.0', 'id' => $name, 'method' => 'analyze', 'params' => ['overlays' => [$overlay]],
            ], JSON_THROW_ON_ERROR) . "\n");
            $expected[$name] = $new_issues;
        }

        $server = self::newProcess(
            [PHP_BINARY, __DIR__ . '/../../psalm', '--overlay-server', '--threads=2', '--no-progress'],
            self::$project,
            self::agentEnvVarsToUnset(),
        );
        $server->setInput($input);
        $server->start();
        $output = '';
        $server->waitUntil(static function (string $type, string $data) use (&$output, $expected): bool {
            $output .= $type === Process::OUT ? $data : '';

            return substr_count($output, "\n") === count($expected);
        });
        $input->close();
        $this->assertSame(0, $server->wait(), $server->getErrorOutput());

        $answers = [];
        foreach (explode("\n", trim($output)) as $line) {
            /** @var array{id: string, result?: array{new_issues: list<IssueArray>}} $answer */
            $answer = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $answers[$answer['id']] = isset($answer['result']) ? self::describe($answer['result']['new_issues']) : $line;
        }
        ksort($expected);
        ksort($answers);
        $this->assertSame($expected, $answers);
    }

    /**
     * @return iterable<string, array{string, string, string, string, list<string>}>
     * @psalm-pure
     */
    public static function provideChanges(): iterable
    {
        yield 'body, no new issue' => ['src/Cart.php', 'return 1;', 'return 2;', Strategy::BODY, []];
        yield 'body' => [
            'src/Cart.php', 'return 1;', 'return 0;', Strategy::BODY,
            ['InvalidReturnStatement src/Cart.php:5', 'InvalidReturnType src/Cart.php:4'],
        ];
        yield 'visibility' => [
            'src/Price.php', 'public function cents', 'protected function cents', Strategy::VISIBILITY,
            ['InaccessibleMethod src/Cart.php:8'],
        ];
        yield 'return type' => [
            'src/Price.php', 'cents(): int', 'cents(): ?int', Strategy::SIGNATURE,
            [
                'InvalidNullableReturnType src/Cart.php:8',
                'LessSpecificReturnType src/Price.php:6',
                'NullableReturnStatement src/Cart.php:8',
            ],
        ];
        yield 'interface of a class that another file uses without its name' => [
            'src/Thing.php', ' implements Named', '', Strategy::DECLARATIONS,
            ['InvalidReturnStatement src/Consumer.php:3', 'InvalidReturnType src/Consumer.php:3'],
        ];
        yield 'class constant' => [
            'src/Price.php', 'MIN = 1', 'MIN = 2', Strategy::FRESH,
            ['InvalidReturnStatement src/Cart.php:7', 'InvalidReturnType src/Cart.php:6'],
        ];
        yield 'function of a file Composer loads' => [
            'src/functions.php', 'string { return "no. " . (string) $id; }', 'int { return $id; }', Strategy::FRESH,
            ['InvalidReturnStatement src/Cart.php:9', 'InvalidReturnType src/Cart.php:9'],
        ];

        yield 'int-mask of the same ints' => [
            'src/Flags.php', '0|1|2|3', 'int-mask<1, 2>', Strategy::SIGNATURE, ['IntMaskComparison src/Report.php:3'],
        ];
        yield 'constant of a namespace' => [
            'src/Base.php', 'BASE = 1', 'BASE = 2', Strategy::FRESH,
            ['InvalidReturnStatement src/Rates.php:6', 'InvalidReturnType src/Rates.php:5'],
        ];
        yield 'removed class_alias' => [
            'src/aliases.php', 'class_alias(\Shop\Shape::class, "Shop\Figure");', '', Strategy::FRESH,
            ['UnanalyzedCode src/Area.php:3', 'UndefinedClass src/Area.php:3'],
        ];
        yield 'body before an anonymous class that overrides a method' => [
            'src/Factory.php', '"one"', '"three"', Strategy::BODY, [],
        ];

        // the issue is there before
        yield 'literal in the message of an issue' => ['src/Cast.php', '/foo', '/bar', Strategy::BODY, []];
        yield 'line of an issue of the scan' => ['src/TwiceToo.php', 'final', "\n\nfinal", Strategy::FRESH, []];
        yield 'issue of a trait, in another class' => [
            'src/Second.php', 'string { return ""; }', 'int { return 1; }', Strategy::SIGNATURE, [],
        ];
        yield 'issue reported once for all calls, at another call' => [
            'src/CallsToo.php', '/* no call */', '$v->get();', Strategy::SIGNATURE, [],
        ];
    }

    /** @return list<IssueArray> */
    private static function analyze(): array
    {
        $process = self::psalm(['--no-cache', '--output-format=json'], 2);

        /** @var list<IssueArray> */
        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $arguments */
    private static function psalm(array $arguments, int $exit_code): Process
    {
        $process = self::newProcess(
            [PHP_BINARY, __DIR__ . '/../../psalm', '--threads=1', '--no-progress', ...$arguments],
            self::$project,
            [Strategy::DEBUG_ENV => '1'] + self::agentEnvVarsToUnset(),
        );
        $process->run();
        self::assertSame($exit_code, $process->getExitCode(), $process->getErrorOutput() . $process->getOutput());

        return $process;
    }

    /**
     * @param list<IssueArray> $issues
     * @return list<string>
     * @psalm-pure
     */
    private static function describe(array $issues): array
    {
        $descriptions = array_map(
            static fn(array $issue): string => ($issue['severity'] === IssueData::SEVERITY_ERROR ? '' : 'info ')
                . $issue['type'] . ' ' . str_replace('\\', '/', $issue['file_name']) . ':' . $issue['line_from'],
            $issues,
        );
        sort($descriptions);

        return $descriptions;
    }
}
