<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\Analyzer\TraitMethodShare;
use Psalm\IssueBuffer;

use function array_map;
use function json_encode;
use function sort;

use const JSON_THROW_ON_ERROR;

/**
 * experimentalShareTraitAnalysis="true" reports the same issues, taint traces included, as the analysis of each
 * trait method for each class using it
 */
final class TraitMethodShareTest extends TestCase
{
    #[DataProvider('providerTraits')]
    public function testSharingReportsTheSameIssues(string $code, int $replays): void
    {
        $unshared = $this->getIssues($code, false);
        self::assertSame(0, TraitMethodShare::getReplayCount());

        $this->tearDown();
        $this->setUp();

        self::assertSame($unshared, $this->getIssues($code, true));
        self::assertSame($replays, TraitMethodShare::getReplayCount());
    }

    public function testAnIssueThrownDuringARecordingStopsIt(): void
    {
        TraitMethodShare::reset($this->project_analyzer->getCodebase());
        $this->testConfig->experimental_share_trait_analysis = true;
        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile(
            $file_path,
            '<?php
                trait Undefined {
                    public function f(): void { undefined_function(); }
                }

                final class A { use Undefined; }',
        );

        try {
            $this->analyzeFile($file_path, new Context(), false);
            self::fail('UndefinedFunction is not thrown');
        } catch (CodeException) {
        }

        self::assertNull(IssueBuffer::$trait_share_log);
        self::assertNull($this->project_analyzer->getCodebase()->code_use_graph->trait_share_log);
    }

    /**
     * @return list<string>
     */
    private function getIssues(string $code, bool $share): array
    {
        TraitMethodShare::reset($this->project_analyzer->getCodebase());
        $this->testConfig->throw_exception = false;
        $this->testConfig->experimental_share_trait_analysis = $share;
        $this->project_analyzer->getCodebase()->reportUnusedCode();
        $this->project_analyzer->getCodebase()->reportUnusedVariables();
        $this->project_analyzer->setPhpVersion('8.0', 'tests');

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context(), false, true);
        $this->project_analyzer->consolidateAnalyzedData();

        $issues = array_map(
            static fn(IssueData $issue): string => $issue->type . ' ' . $issue->line_from . ':' . $issue->column_from
                . ' ' . $issue->message . ' ' . json_encode($issue->taint_trace, JSON_THROW_ON_ERROR),
            IssueBuffer::getIssuesDataForFile($file_path),
        );
        sort($issues);

        return $issues;
    }

    /**
     * @return iterable<string, array{string, int}>
     * @psalm-pure
     */
    public static function providerTraits(): iterable
    {
        yield 'taintThroughTheMethodOfAnotherClass' => [
            '<?php
                trait Renders {
                    public function render(string $s): string {
                        $out = "<b>" . $s . "</b>";
                        echo $out;
                        return $out;
                    }
                }

                final class A { use Renders; }
                final class B { use Renders; }
                final class C { use Renders; }

                (new A())->render("safe");
                echo (new C())->render((string) $_GET["x"]);',
            2,
        ];

        // Helper is used through B::used() only, and A not at all
        yield 'unusedCodeOfEachClass' => [
            '<?php
                final class Helper {
                    public static function twice(int $i): int { return $i * 2; }
                }

                trait Helpers {
                    public function used(int $i): int {
                        $unused = 5;
                        return Helper::twice($i);
                    }

                    private function neverCalled(int $i): int {
                        return $i * 2;
                    }
                }

                final class A { use Helpers; }
                final class B { use Helpers; }

                echo (new B())->used(2);',
            2,
        ];
        yield 'mixedIssuesInTheBody' => [
            '<?php
                trait Decodes {
                    public function decode(string $json): int {
                        /** @psalm-suppress MixedAssignment */
                        $data = json_decode($json);
                        $sum = 0;
                        foreach ((array) $data as $value) {
                            $sum += $value;
                        }
                        return $sum;
                    }
                }

                final class A { use Decodes; }
                final class B { use Decodes; }

                echo (new A())->decode("1") + (new B())->decode("2");',
            1,
        ];

        // the method of the parent each one overrides is compared with it
        yield 'overridingTheMethodOfAParent' => [
            '<?php
                class P {
                    /** @psalm-capabilities read-props */
                    public function work(): int { return 1; }
                }

                trait Works {
                    public function work(): int { echo "x"; return 2; }
                }

                final class A { use Works; }
                final class B extends P { use Works; }
                final class C extends P { use Works; }

                echo (new A())->work() + (new B())->work() + (new C())->work();',
            1,
        ];

        // the visibility of a protected method depends on the class the code runs in
        yield 'protectedMethodOfTheParentOfOneClass' => [
            '<?php
                class P {
                    protected static function prot(): int { return 1; }
                }

                trait CallsProt {
                    public function callIt(): int { return P::prot(); }
                }

                final class A extends P { use CallsProt; }
                final class B { use CallsProt; }
                final class C { use CallsProt; }

                echo (new A())->callIt() + (new B())->callIt() + (new C())->callIt();',
            0,
        ];

        yield 'methodUsingThis' => [
            '<?php
                trait Named {
                    public function name(): string { return $this->name; }
                }

                final class A { use Named; public string $name = "a"; }
                final class B { use Named; public int $name = 1; }

                echo (new A())->name() . (new B())->name();',
            0,
        ];

        yield 'thisWithoutMembers' => [
            '<?php
                trait Counted {
                    public function isCountable(): bool { return $this instanceof Countable; }
                }

                final class A implements Countable { use Counted; public function count(): int { return 0; } }
                final class B { use Counted; }

                echo (new A())->isCountable() ? (new B())->isCountable() ? 1 : 2 : 3;',
            0,
        ];
        yield 'staticVariableAndClosure' => [
            '<?php
                trait Counts {
                    public function next(int $step): int {
                        static $count = 0;
                        $add = fn(int $i): int => $i + $step;
                        $count = $add((int) $count);
                        return $count;
                    }
                }

                final class A { use Counts; }
                final class B { use Counts; }

                echo (new A())->next(1) + (new B())->next(2);',
            1,
        ];

        // B::greet is shared, B::hello is analyzed
        yield 'aliasedMethod' => [
            '<?php
                trait Greets {
                    public function greet(string $name): string { return "hi " . $name; }
                }

                final class A { use Greets; }
                final class B { use Greets { greet as hello; } }

                echo (new A())->greet("a") . (new B())->hello((string) $_GET["n"]);',
            1,
        ];
    }
}
