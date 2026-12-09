<?php

declare(strict_types=1);

namespace Psalm\Tests;

use FilesystemIterator;
use Override;
use PhpToken;
use Psalm\CodeLocation\Raw;
use Psalm\Context;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\SideAnalysis;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\ConfigIssue;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Type;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function array_map;
use function dirname;
use function file_get_contents;
use function in_array;
use function ksort;
use function str_replace;
use function strlen;
use function substr;

use const DIRECTORY_SEPARATOR;
use const T_DOUBLE_COLON;
use const T_NULLSAFE_OBJECT_OPERATOR;
use const T_OBJECT_OPERATOR;
use const T_STRING;

final class SideAnalysisTest extends TestCase
{
    /**
     * What brackets the issues, the node data and the type coverage of an analysis: only SideAnalysis calls it,
     * so that no analysis discards one of them and forgets another.
     */
    private const BRACKETS = [
        'startRecording',
        'clearRecordingLevel',
        'stopRecording',
        'startTrial',
        'rollbackTrial',
        'getMixedCountsForFile',
        'setMixedCountsForFile',
        'startUncounted',
        'stopUncounted',
    ];

    /**
     * The calls of BRACKETS in src/, by file. Besides SideAnalysis, the files listed record the issues of the code
     * as written, which they filter before reporting them: that is no side analysis, and nothing else is bracketed.
     * A new entry here needs the same reason; an analysis Psalm runs on the side goes through SideAnalysis::run().
     */
    private const CALLS = [
        'Psalm/Internal/Analyzer/SideAnalysis.php' => [
            'clearRecordingLevel' => 2,
            'getMixedCountsForFile' => 1,
            'rollbackTrial' => 2,
            'setMixedCountsForFile' => 1,
            'startRecording' => 1,
            'startTrial' => 1,
            'startUncounted' => 1,
            'stopRecording' => 2,
            'stopUncounted' => 1,
        ],
        // the counts of a file analysed again start from zero
        'Psalm/Internal/Codebase/Analyzer.php' => ['setMixedCountsForFile' => 1],
        // the issues of the attribute's `new`, without UndefinedClass for the attribute itself
        'Psalm/Internal/Analyzer/AttributesAnalyzer.php' => self::ONE_RECORDING,
        // the issues of the loop of a do-while, compared with those of its first iteration
        'Psalm/Internal/Analyzer/Statements/Block/DoAnalyzer.php' => self::ONE_RECORDING,
        // the issues of a body iterating nothing, without those due to the never item
        'Psalm/Internal/Analyzer/Statements/Block/ForeachAnalyzer.php' => self::ONE_RECORDING,
        // the issues of each pass: those of the last one are reported
        'Psalm/Internal/Analyzer/Statements/Block/LoopAnalyzer.php' => [
            'clearRecordingLevel' => 2,
            'startRecording' => 2,
            'stopRecording' => 2,
        ],
        // the issues of an array built once per shape of what it unpacks, reported once
        'Psalm/Internal/Analyzer/Statements/Expression/ArrayAnalyzer.php' => [
            'clearRecordingLevel' => 3,
            'startRecording' => 3,
            'stopRecording' => 3,
        ],
        // the issues of assertions, without RedundantCondition where another receiver or assertion narrows
        'Psalm/Internal/Analyzer/Statements/Expression/Call/UnionReceiverAssertions.php' => self::ONE_RECORDING,
        'Psalm/Internal/Analyzer/Statements/Expression/CallAnalyzer.php' => self::ONE_RECORDING,
        'Psalm/Internal/Type/AssertionReconciler.php' => self::ONE_RECORDING,
        'Psalm/Type/Reconciler.php' => self::ONE_RECORDING,
        // side analyses that count in the type coverage until the step that moves them to SideAnalysis::run()
        'Psalm/Internal/Analyzer/InheritedMethodTaints.php' => self::ONE_RECORDING,
        'Psalm/Internal/Analyzer/Statements/Expression/Call/RekeyedArrayTaints.php' => self::ONE_RECORDING,
        'Psalm/Internal/Provider/ReturnTypeProvider/ArrayMapReturnTypeProvider.php' => self::ONE_RECORDING,
    ];

    private const ONE_RECORDING = ['clearRecordingLevel' => 1, 'startRecording' => 1, 'stopRecording' => 1];

    private StatementsAnalyzer $statements_analyzer;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->statements_analyzer = new StatementsAnalyzer(
            new FileAnalyzer($this->project_analyzer, 'somefile.php', 'somefile.php'),
            new NodeDataProvider(),
            false,
        );
    }

    public function testOnlySideAnalysisBracketsAnalyses(): void
    {
        $src_dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $calls = [];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src_dir, FilesystemIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $previous = null;

            foreach (PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
                if ($token->isIgnorable()) {
                    continue;
                }

                if ($token->id === T_STRING
                    && in_array($token->text, self::BRACKETS, true)
                    && $previous?->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) === true
                ) {
                    $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($src_dir)));
                    $calls[$path][$token->text] = ($calls[$path][$token->text] ?? 0) + 1;
                }

                $previous = $token;
            }
        }

        $expected = self::CALLS;
        ksort($expected);
        ksort($calls);

        foreach ($calls as &$file_calls) {
            ksort($file_calls);
        }

        $this->assertSame(
            $expected,
            $calls,
            'An analysis Psalm runs besides the one of the code as written goes through SideAnalysis::run(), which'
                . ' brackets its issues, its node data and the type coverage together',
        );
    }

    public function testAThrowLeavesWhatWasThereBefore(): void
    {
        $statements_analyzer = $this->statements_analyzer;
        $analyzer = $this->project_analyzer->getCodebase()->analyzer;
        $file_path = $statements_analyzer->getFilePath();
        $node = new VirtualVariable('a');
        $enclosing_node = new VirtualVariable('b');
        $thrown = new RuntimeException('thrown by the analysis');

        $analyzer->setMixedCountsForFile($file_path, [1, 2]);

        // the recording level and the trial of an enclosing analysis, which hold what it found
        IssueBuffer::startRecording();
        IssueBuffer::maybeAdd(new ConfigIssue(
            'reported by the enclosing analysis',
            new Raw('<?php $a;', $file_path, 'somefile.php', 6, 8),
        ));
        $statements_analyzer->node_data->startTrial();
        $statements_analyzer->node_data->setType($enclosing_node, Type::getInt());

        try {
            SideAnalysis::run(
                $statements_analyzer,
                static function () use ($statements_analyzer, $analyzer, $file_path, $node, $thrown): void {
                    $analyzer->incrementMixedCount($file_path);
                    $statements_analyzer->node_data->setType($node, Type::getInt());

                    // what an analysis that throws leaves open
                    IssueBuffer::startRecording();
                    $statements_analyzer->node_data->startTrial();
                    $statements_analyzer->addSuppressedIssues(['MixedAssignment']);

                    throw $thrown;
                },
                suppressed_issues: ['MixedArgument'],
            );
            $this->fail('SideAnalysis swallowed the exception');
        } catch (RuntimeException $e) {
            $this->assertSame($thrown, $e);
        }

        $this->assertSame([1, 2], $analyzer->getMixedCountsForFile($file_path));
        $this->assertSame(1, IssueBuffer::getRecordingLevel());
        $this->assertSame(1, $statements_analyzer->node_data->getTrialDepth());
        $this->assertNull($statements_analyzer->node_data->getType($node));
        $this->assertSame('int', $statements_analyzer->node_data->getType($enclosing_node)?->getId());
        $this->assertSame(
            [ConfigIssue::class],
            array_map(static fn(CodeIssue $issue): string => $issue::class, IssueBuffer::clearRecordingLevel()),
        );
        IssueBuffer::stopRecording();
        $statements_analyzer->node_data->rollbackTrial();
        $this->assertSame(['MixedAssignment' => 'MixedAssignment'], $statements_analyzer->getSuppressedIssues());

        $analyzer->incrementMixedCount($file_path);
        $this->assertSame([2, 2], $analyzer->getMixedCountsForFile($file_path));
    }

    public function testNothingASideAnalysisAnalysesCounts(): void
    {
        $analyzer = $this->project_analyzer->getCodebase()->analyzer;
        $file_path = $this->statements_analyzer->getFilePath();
        $context = new Context();
        // a closure is analysed by a StatementsAnalyzer of its own
        $closure_analyzer = new StatementsAnalyzer(
            new FileAnalyzer($this->project_analyzer, 'somefile.php', 'somefile.php'),
            new NodeDataProvider(),
            false,
        );

        $analyzer->incrementMixedCount('decremented.php');

        SideAnalysis::run(
            $this->statements_analyzer,
            static function () use ($analyzer, $closure_analyzer, $context): void {
                $closure_analyzer->countMixed($context, false);
                $analyzer->incrementMixedCount('mixed.php');
                $analyzer->incrementNonMixedCount('nonmixed.php');
                $analyzer->decrementMixedCount('decremented.php');
            },
            SideAnalysis::KEEP_ALL,
        );

        $this->assertSame([0, 0], $analyzer->getMixedCountsForFile($file_path));
        $this->assertSame([0, 0], $analyzer->getMixedCountsForFile('mixed.php'));
        $this->assertSame([0, 0], $analyzer->getMixedCountsForFile('nonmixed.php'));
        $this->assertSame([1, 0], $analyzer->getMixedCountsForFile('decremented.php'));
    }

    /**
     * Outside a side analysis, a level that an analysis returning leaves open (a loop's `return false`) stays open,
     * and the level closed after the analysis is that one: the same happens inside a side analysis
     */
    public function testALevelAnAnalysisThatReturnsLeavesOpenStaysOpen(): void
    {
        SideAnalysis::run(
            $this->statements_analyzer,
            static function (): void {
                IssueBuffer::startRecording();
            },
        );

        $level = IssueBuffer::getRecordingLevel();

        while (IssueBuffer::getRecordingLevel() > 0) {
            IssueBuffer::clearRecordingLevel();
            IssueBuffer::stopRecording();
        }

        $this->assertSame(1, $level);
    }

    public function testNestedAnalysesKeepWhatEachAsksFor(): void
    {
        $statements_analyzer = $this->statements_analyzer;
        $analyzer = $this->project_analyzer->getCodebase()->analyzer;
        $file_path = $statements_analyzer->getFilePath();
        $kept = new VirtualVariable('kept');
        $discarded = new VirtualVariable('discarded');

        $analyzer->incrementNonMixedCount($file_path);

        $levels = SideAnalysis::run(
            $statements_analyzer,
            static function () use ($statements_analyzer, $analyzer, $file_path, $kept, $discarded): array {
                $analyzer->incrementMixedCount($file_path);
                $statements_analyzer->node_data->setType($kept, Type::getInt());
                $levels = [IssueBuffer::getRecordingLevel()];

                SideAnalysis::run(
                    $statements_analyzer,
                    static function () use ($statements_analyzer, $analyzer, $file_path, $discarded, &$levels): void {
                        $analyzer->incrementMixedCount($file_path);
                        $statements_analyzer->node_data->setType($discarded, Type::getInt());
                        $levels[] = IssueBuffer::getRecordingLevel();

                        IssueBuffer::maybeAdd(new ConfigIssue(
                            'reported by the analysis',
                            new Raw('<?php $a;', $file_path, 'somefile.php', 6, 8),
                        ));
                    },
                    issues: $issues,
                );

                // the enclosing side analysis is still running
                $analyzer->incrementNonMixedCount($file_path);

                $levels[] = IssueBuffer::getRecordingLevel();
                $levels[] = array_map(static fn(CodeIssue $issue): string => $issue::class, $issues ?? []);

                return $levels;
            },
            SideAnalysis::KEEP_ALL,
        );

        $this->assertSame([0, 1, 0, [ConfigIssue::class]], $levels);
        $this->assertSame([0, 1], $analyzer->getMixedCountsForFile($file_path));
        $this->assertNotNull($statements_analyzer->node_data->getType($kept));
        $this->assertNull($statements_analyzer->node_data->getType($discarded));
    }

    public function testASupersededPassIsNotCounted(): void
    {
        $analyzer = $this->project_analyzer->getCodebase()->analyzer;
        $file_path = $this->statements_analyzer->getFilePath();

        $analyzer->incrementNonMixedCount($file_path);
        $passes = SideAnalysis::startPass($this->statements_analyzer);

        $analyzer->incrementMixedCount($file_path);
        $passes->supersede();
        $this->assertSame([0, 1], $analyzer->getMixedCountsForFile($file_path));

        $analyzer->incrementNonMixedCount($file_path);
        $passes->supersede();
        $analyzer->incrementMixedCount($file_path);

        $this->assertSame([1, 1], $analyzer->getMixedCountsForFile($file_path));
    }
}
