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
use Psalm\Internal\Analyzer\Statements\Expression\Call\CallTargets;
use Psalm\Internal\Analyzer\StatementsAnalyzer;
use Psalm\Internal\Provider\NodeDataProvider;
use Psalm\Issue\CodeIssue;
use Psalm\Issue\ConfigIssue;
use Psalm\IssueBuffer;
use Psalm\Node\Expr\VirtualMethodCall;
use Psalm\Node\Expr\VirtualVariable;
use Psalm\Node\VirtualArg;
use Psalm\Type;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function array_filter;
use function array_map;
use function array_pop;
use function array_values;
use function count;
use function dirname;
use function file_get_contents;
use function in_array;
use function is_string;
use function ksort;
use function ord;
use function preg_match;
use function str_replace;
use function strlen;
use function substr;

use const DIRECTORY_SEPARATOR;
use const T_DOUBLE_COLON;
use const T_NAME_FULLY_QUALIFIED;
use const T_NAME_QUALIFIED;
use const T_NEW;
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
        'startCallTargets',
        'stopCallTargets',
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
        // a call analysed once for each of its targets: an argument a later target analyses again counts once
        'Psalm/Internal/Analyzer/Statements/Expression/Call/CallTargets.php' => [
            'startCallTargets' => 1,
            'stopCallTargets' => 1,
        ],
    ];

    private const ONE_RECORDING = ['clearRecordingLevel' => 1, 'startRecording' => 1, 'stopRecording' => 1];

    /**
     * By file: the nodes Psalm builds (`new VirtualMethodCall(...)`) inside an argument of SideAnalysis::run() or
     * outside one, and the method calls made inside one. A node built outside is the only analysis of the code it
     * stands for (`$i++` as `$i = $i + 1`), or is analysed in a run() further on. A change here changes what Psalm
     * analyses on the side: a node analysed again, or analysed for a call PHP makes itself, goes in a run().
     */
    private const SIDE_ANALYSES = [
        'Psalm/Internal/Analyzer/ClassAnalyzer.php' => ['built outside run' => 17],
        'Psalm/Internal/Analyzer/FileAnalyzer.php' => ['built outside run' => 1],
        'Psalm/Internal/Analyzer/FunctionLikeAnalyzer.php' => [
            'built in run' => 4,
            'built outside run' => 2,
            'calls in run' => 4,
        ],
        'Psalm/Internal/Analyzer/InheritedMethodTaints.php' => ['calls in run' => 1],
        'Psalm/Internal/Analyzer/Statements/Block/DoAnalyzer.php' => ['calls in run' => 1],
        'Psalm/Internal/Analyzer/Statements/Block/ForeachAnalyzer.php' => [
            'built outside run' => 6,
            'calls in run' => 1,
        ],
        'Psalm/Internal/Analyzer/Statements/Block/IfElse/IfAnalyzer.php' => [
            'built in run' => 4,
            'built outside run' => 1,
            'calls in run' => 7,
        ],
        'Psalm/Internal/Analyzer/Statements/Block/LoopAnalyzer.php' => ['built outside run' => 1],
        'Psalm/Internal/Analyzer/Statements/Block/SwitchCaseAnalyzer.php' => ['built outside run' => 28],
        'Psalm/Internal/Analyzer/Statements/Block/TryAnalyzer.php' => ['calls in run' => 1],
        'Psalm/Internal/Analyzer/Statements/Expression/AssertionFinder.php' => ['built outside run' => 1],
        'Psalm/Internal/Analyzer/Statements/Expression/Assignment/ArrayAssignmentAnalyzer.php' => ['calls in run' => 2],
        'Psalm/Internal/Analyzer/Statements/Expression/Assignment/InstancePropertyAssignmentAnalyzer.php' => [
            'built outside run' => 7,
            'calls in run' => 1,
        ],
        'Psalm/Internal/Analyzer/Statements/Expression/AssignmentAnalyzer.php' => ['built outside run' => 15],
        'Psalm/Internal/Analyzer/Statements/Expression/BinaryOp/AndAnalyzer.php' => ['built outside run' => 2],
        'Psalm/Internal/Analyzer/Statements/Expression/BinaryOp/CoalesceAnalyzer.php' => ['built outside run' => 3],
        'Psalm/Internal/Analyzer/Statements/Expression/BinaryOp/OrAnalyzer.php' => ['built outside run' => 3],
        'Psalm/Internal/Analyzer/Statements/Expression/BinaryOp/PipeAnalyzer.php' => ['built outside run' => 8],
        'Psalm/Internal/Analyzer/Statements/Expression/Call/ArgumentsAnalyzer.php' => [
            'built outside run' => 1,
            'calls in run' => 1,
        ],
        'Psalm/Internal/Analyzer/Statements/Expression/Call/ArrayFunctionArgumentsAnalyzer.php' => [
            'built outside run' => 1,
        ],
        'Psalm/Internal/Analyzer/Statements/Expression/Call/BuiltinCallArguments.php' => ['built outside run' => 7],
        'Psalm/Internal/Analyzer/Statements/Expression/Call/FunctionCallAnalyzer.php' => [
            'built outside run' => 11,
            'calls in run' => 4,
        ],
        'Psalm/Internal/Analyzer/Statements/Expression/Call/FunctionCallReturnTypeFetcher.php' => [
            'built outside run' => 4,
            'calls in run' => 1,
        ],
        'Psalm/Internal/Analyzer/Statements/Expression/Call/Method/ExistingAtomicMethodCallAnalyzer.php' => [
            'built outside run' => 2,
        ],
        'Psalm/Internal/Analyzer/Statements/Expression/Call/Method/MissingMethodCallHandler.php' => [
            'built outside run' => 6,
        ],
        'Psalm/Internal/Analyzer/Statements/Expression/Call/NamedFunctionCallHandler.php' => ['built outside run' => 4],
        'Psalm/Internal/Analyzer/Statements/Expression/Call/OverloadSelector.php' => ['calls in run' => 2],
        'Psalm/Internal/Analyzer/Statements/Expression/Call/RekeyedArrayTaints.php' => ['calls in run' => 1],
        'Psalm/Internal/Analyzer/Statements/Expression/Call/StaticMethod/AtomicStaticCallAnalyzer.php' => [
            'built outside run' => 2,
        ],
        'Psalm/Internal/Analyzer/Statements/Expression/CallAnalyzer.php' => ['built outside run' => 4],
        'Psalm/Internal/Analyzer/Statements/Expression/Fetch/ArrayFetchAnalyzer.php' => [
            'built outside run' => 22,
            'calls in run' => 1,
        ],
        'Psalm/Internal/Analyzer/Statements/Expression/Fetch/AtomicPropertyFetchAnalyzer.php' => [
            'built outside run' => 4,
            'calls in run' => 1,
        ],
        'Psalm/Internal/Analyzer/Statements/Expression/Fetch/StaticPropertyFetchAnalyzer.php' => [
            'built outside run' => 4,
        ],
        'Psalm/Internal/Analyzer/Statements/Expression/IncDecExpressionAnalyzer.php' => ['built outside run' => 5],
        'Psalm/Internal/Analyzer/Statements/Expression/IncludeAnalyzer.php' => ['built outside run' => 3],
        'Psalm/Internal/Analyzer/Statements/Expression/IssetAnalyzer.php' => ['built outside run' => 1],
        'Psalm/Internal/Analyzer/Statements/Expression/MatchAnalyzer.php' => [
            'built outside run' => 23,
            'calls in run' => 2,
        ],
        'Psalm/Internal/Analyzer/Statements/Expression/NullsafeAnalyzer.php' => ['built outside run' => 19],
        'Psalm/Internal/Analyzer/Statements/Expression/TernaryAnalyzer.php' => ['built outside run' => 1],
        'Psalm/Internal/Analyzer/Statements/ExpressionAnalyzer.php' => ['built outside run' => 4, 'calls in run' => 2],
        'Psalm/Internal/Codebase/DynamicPropertyTaints.php' => [
            'built in run' => 2,
            'built outside run' => 9,
            'calls in run' => 6,
        ],
        'Psalm/Internal/Provider/ReturnTypeProvider/ArrayFilterReturnTypeProvider.php' => ['built outside run' => 2],
        'Psalm/Internal/Provider/ReturnTypeProvider/ArrayMapReturnTypeProvider.php' => [
            'built outside run' => 11,
            'calls in run' => 5,
        ],
    ];

    /**
     * The files whose built nodes are printed or reasoned about, never analysed
     */
    private const NOT_ANALYSED = [
        'Psalm/Internal/Algebra/FormulaGenerator.php',
        'Psalm/Internal/Stubs/Generator/ClassLikeStubGenerator.php',
        'Psalm/Internal/Stubs/Generator/StubsGenerator.php',
    ];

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
        $calls = self::countInSrc(
            static fn(array $tokens, int $i): ?string => $tokens[$i]->id === T_STRING
                && in_array($tokens[$i]->text, self::BRACKETS, true)
                && ($tokens[$i - 1] ?? null)?->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR])
                    === true
                ? $tokens[$i]->text
                : null,
        );

        $expected = self::CALLS;
        ksort($expected);

        $this->assertSame(
            $expected,
            $calls,
            'An analysis Psalm runs besides the one of the code as written goes through SideAnalysis::run(), which'
                . ' brackets its issues, its node data and the type coverage together',
        );
    }

    public function testWhatIsAnalysedOnTheSideIsListed(): void
    {
        $side_analyses = self::countInSrc(
            static function (array $tokens, int $i, bool $in_run): ?string {
                $token = $tokens[$i];
                $previous = $tokens[$i - 1] ?? null;

                if ($previous?->id === T_NEW
                    && $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])
                    && preg_match('/(^|\\\\)Virtual[A-Z]\w*$/', $token->text) === 1
                ) {
                    return $in_run ? 'built in run' : 'built outside run';
                }

                return $in_run
                    && $token->id === T_STRING
                    && $previous?->is([T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) === true
                    && ($tokens[$i + 1] ?? null)?->id === ord('(')
                    ? 'calls in run'
                    : null;
            },
        );

        foreach (self::NOT_ANALYSED as $file) {
            unset($side_analyses[$file]['built outside run']);
            if (($side_analyses[$file] ?? []) === []) {
                unset($side_analyses[$file]);
            }
        }

        $this->assertSame(
            self::SIDE_ANALYSES,
            $side_analyses,
            'What Psalm analyses on the side changed: see SIDE_ANALYSES',
        );
    }

    /**
     * @param callable(list<PhpToken>, int, bool): ?string $name what the token at an offset of the file's tokens is
     *     counted as, given whether it is in an argument of SideAnalysis::run()
     * @return array<string, array<string, int>> the counts of each file of src/ that has some, sorted
     */
    private static function countInSrc(callable $name): array
    {
        $src_dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $counts = [];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src_dir, FilesystemIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $tokens = array_values(array_filter(
                PhpToken::tokenize((string) file_get_contents($file->getPathname())),
                static fn(PhpToken $token): bool => !$token->isIgnorable(),
            ));
            $depth = 0;
            // the parenthesis depths of the arguments of SideAnalysis::run() calls the token is in
            $run_depths = [];

            foreach ($tokens as $i => $token) {
                // by id: the text of a part of a string can be a parenthesis too (`"$label)"`)
                if ($token->id === ord('(')) {
                    $depth++;

                    if ($i >= 3
                        && $tokens[$i - 1]->text === 'run'
                        && $tokens[$i - 2]->id === T_DOUBLE_COLON
                        && $tokens[$i - 3]->text === 'SideAnalysis'
                    ) {
                        $run_depths[] = $depth;
                    }
                } elseif ($token->id === ord(')')) {
                    if ($run_depths !== [] && $run_depths[count($run_depths) - 1] === $depth) {
                        array_pop($run_depths);
                    }

                    $depth--;
                }

                $counted_as = $name($tokens, $i, $run_depths !== []);

                if (is_string($counted_as)) {
                    $path = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($src_dir)));
                    $counts[$path][$counted_as] = ($counts[$path][$counted_as] ?? 0) + 1;
                }
            }
        }

        ksort($counts);

        foreach ($counts as &$file_counts) {
            ksort($file_counts);
        }

        return $counts;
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

    public function testTheVerdictOfAnArgumentCountsWhenTheFrameCloses(): void
    {
        $statements_analyzer = $this->statements_analyzer;
        $analyzer = $this->project_analyzer->getCodebase()->analyzer;
        $file_path = $statements_analyzer->getFilePath();
        $context = new Context();
        $argument = new VirtualVariable('x');
        $call = new VirtualMethodCall(new VirtualVariable('o'), 'f', [new VirtualArg($argument)]);

        $started = CallTargets::start($statements_analyzer, $call);
        CallTargets::next($statements_analyzer, $call);
        $statements_analyzer->countArgument($context, $argument, false);
        $this->assertSame([0, 0], $analyzer->getMixedCountsForFile($file_path));

        CallTargets::stop($statements_analyzer, $started);

        $this->assertSame([0, 1], $analyzer->getMixedCountsForFile($file_path));

        $statements_analyzer->countArgument($context, $argument, true);
        $this->assertSame([1, 1], $analyzer->getMixedCountsForFile($file_path));
    }
}
