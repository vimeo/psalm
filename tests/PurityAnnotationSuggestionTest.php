<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Context;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;

use function array_column;
use function array_filter;
use function array_unique;
use function array_values;
use function explode;
use function implode;
use function in_array;
use function sort;
use function str_contains;

final class PurityAnnotationSuggestionTest extends TestCase
{
    private const SUGGESTIONS = [
        'MissingAbstractPureAnnotation',
        'MissingImmutableAnnotation',
        'MissingInterfaceImmutableAnnotation',
        'MissingPureAnnotation',
    ];

    /**
     * @return array<string, array{bool, bool, list<string>, bool}>
     * @psalm-pure
     */
    public static function providerSuggestions(): array
    {
        return [
            'offByDefault' => [false, false, [], false],
            'offByDefaultWithTaintAnalysis' => [false, true, [], false],
            'onWithoutTaintAnalysis' => [true, false, self::SUGGESTIONS, false],
            'onWithTaintAnalysis' => [true, true, self::SUGGESTIONS, true],
        ];
    }

    /**
     * @param list<string> $expected_types
     */
    #[DataProvider('providerSuggestions')]
    public function testSuggestions(
        bool $suggest_purity_annotations,
        bool $taint_analysis,
        array $expected_types,
        bool $mentions_security_analysis,
    ): void {
        $this->testConfig->throw_exception = false;
        $this->testConfig->suggest_purity_annotations = $suggest_purity_annotations;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                function slug(string $text): string {
                    return strtolower(trim($text));
                }

                final class Cart {
                    private int $items = 0;

                    public function add(): void {
                        $this->items++;
                    }

                    public function count(): int {
                        return $this->items;
                    }
                }

                final class Money {
                    public function __construct(public readonly int $cents) {}
                }

                interface Shape {
                    public function area(): float;
                }

                abstract class Base {
                    abstract public function run(): void;
                }',
        );

        $this->project_analyzer->setPhpVersion('8.1', 'tests');
        $this->analyzeFile($file_path, new Context(), false, $taint_analysis);
        $this->project_analyzer->consolidateAnalyzedData();

        $issues = array_values(array_filter(
            IssueBuffer::getIssuesDataForFile($file_path),
            static fn(IssueData $issue): bool => in_array($issue->type, self::SUGGESTIONS, true),
        ));

        $types = array_values(array_unique(array_column($issues, 'type')));
        sort($types);
        self::assertSame($expected_types, $types);

        $mentions = false;
        foreach ($issues as $issue) {
            $mentions = $mentions || str_contains($issue->message, 'security analysis');
        }
        self::assertSame(
            $mentions_security_analysis,
            $mentions,
            implode("\n", array_column($issues, 'message')),
        );
    }

    public function testClassOfABracketedGlobalNamespaceIsSuggestedAnImmutableAnnotation(): void
    {
        $this->testConfig->throw_exception = false;
        $this->testConfig->suggest_purity_annotations = true;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                namespace {
                    final class InGlobal {
                        public function get(): int { return 1; }
                    }
                }
                namespace Foo {
                    final class InFoo {
                        public function get(): int { return 1; }
                    }
                }',
        );

        $this->analyzeFile($file_path, new Context());
        $this->project_analyzer->consolidateAnalyzedData();

        $lines = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'MissingImmutableAnnotation') {
                $lines[] = $issue->line_from;
            }
        }

        self::assertSame([3, 8], $lines);
    }

    public function testClassIsSuggestedTheAnnotationAllItsMethodsNeed(): void
    {
        $this->testConfig->throw_exception = false;
        $this->testConfig->suggest_purity_annotations = true;

        $file_path = self::$src_dir_path . 'somefile.php';

        $this->addFile(
            $file_path,
            '<?php
                final class WritesItself {
                    private int $n = 0;
                    public function next(): int { return ++$this->n; }
                    public function get(): int { return $this->n; }
                }
                final class WritesThroughACall {
                    private int $n = 0;
                    public function next(): int { return $this->add(); }
                    private function add(): int { return ++$this->n; }
                }
                final class Prints {
                    public function get(): int { echo "x"; return 1; }
                }
                trait PrintsWhenBuilt {
                    public function __construct() { echo "x"; }
                }
                final class BuiltByATrait {
                    use PrintsWhenBuilt;
                    public function get(): int { return 1; }
                }
                final class Reads {
                    public function get(): int { return 1; }
                }
                abstract class ReturnsNothing {
                    public function get(): int { return 1; }
                    abstract public function run(): void;
                }',
        );

        $this->analyzeFile($file_path, new Context());
        $this->project_analyzer->consolidateAnalyzedData();

        $suggestions = [];
        foreach (IssueBuffer::getIssuesDataForFile($file_path) as $issue) {
            if ($issue->type === 'MissingImmutableAnnotation') {
                $suggestions[] = explode(' to document', $issue->message)[0];
            }
        }

        self::assertSame(
            [
                'WritesItself could be marked @psalm-capabilities read-props|write-this-props|write-refs',
                'WritesThroughACall could be marked @psalm-capabilities read-props|write-this-props|write-refs',
                'Reads could be marked @psalm-pure',
                'ReturnsNothing could be marked @psalm-immutable',
            ],
            $suggestions,
        );
    }

    public function testToStringCastInfersUnannotatedCallerLikeExplicitCall(): void
    {
        $file_path = $this->addSuggestionFile(
            '<?php
                final class Name {
                    public function __toString(): string {
                        return "x";
                    }
                }

                function viaCast(Name $n): string {
                    return (string) $n;
                }

                function viaCall(Name $n): string {
                    return $n->__toString();
                }',
        );

        self::assertSame(
            [
                '__toString could be marked @psalm-pure to document what it may do and let Psalm enforce it, run with --alter --issues=MissingPureAnnotation to fix this',
                'viaCall could be marked @psalm-pure to document what it may do and let Psalm enforce it, run with --alter --issues=MissingPureAnnotation to fix this',
                'viaCast could be marked @psalm-pure to document what it may do and let Psalm enforce it, run with --alter --issues=MissingPureAnnotation to fix this',
            ],
            $this->getPureSuggestions($file_path),
        );
    }

    public function testConcatenationAndComparisonInferUnannotatedCallerLikeExplicitCall(): void
    {
        $file_path = $this->addSuggestionFile(
            '<?php
                final class Name {
                    public function __toString(): string {
                        return "x";
                    }
                }

                final class LoudName {
                    public function __toString(): string {
                        echo "x";
                        return "x";
                    }
                }

                function viaConcatenation(Name $n): string {
                    return $n . "!";
                }

                function viaComparison(Name $n): bool {
                    return $n == "x";
                }

                function viaCall(Name $n): string {
                    return $n->__toString();
                }

                function loudConcatenation(LoudName $n): string {
                    return $n . "!";
                }

                function loudComparison(LoudName $n): bool {
                    return $n == "x";
                }',
        );

        self::assertSame(
            [
                '__toString could be marked @psalm-pure to document what it may do and let Psalm enforce it, run with --alter --issues=MissingPureAnnotation to fix this',
                'viaCall could be marked @psalm-pure to document what it may do and let Psalm enforce it, run with --alter --issues=MissingPureAnnotation to fix this',
                'viaComparison could be marked @psalm-pure to document what it may do and let Psalm enforce it, run with --alter --issues=MissingPureAnnotation to fix this',
                'viaConcatenation could be marked @psalm-pure to document what it may do and let Psalm enforce it, run with --alter --issues=MissingPureAnnotation to fix this',
            ],
            $this->getPureSuggestions($file_path),
        );
    }

    public function testToStringCastOfAPrivateToStringOfANonFinalClassLeavesTheCallerUninferred(): void
    {
        // a subclass may declare a public __toString, which the conversion calls instead
        $file_path = $this->addSuggestionFile(
            '<?php
                class Name {
                    private function __toString(): string {
                        return "x";
                    }
                }

                function viaCast(Name $n): string {
                    return (string) $n;
                }',
        );

        self::assertSame(
            [
                '__toString could be marked @psalm-pure to document what it may do and let Psalm enforce it, run with --alter --issues=MissingPureAnnotation to fix this',
            ],
            $this->getPureSuggestions($file_path),
        );
    }

    public function testToStringCastOfAReceiverThatMayTakeTheWildcardInfersUnannotatedCallerLikeExplicitCall(): void
    {
        $this->project_analyzer->setPhpVersion('8.1', 'tests');

        // what the purity template of the iterator is bound to is left to the callers, with a `_`
        $file_path = $this->addSuggestionFile(
            '<?php
                /**
                 * @param CachingIterator<int, int, Iterator<int, int>> $it
                 */
                function viaCast(CachingIterator $it): string {
                    return (string) $it;
                }

                /**
                 * @param CachingIterator<int, int, Iterator<int, int>> $it
                 */
                function viaCall(CachingIterator $it): string {
                    return $it->__toString();
                }',
        );

        self::assertSame(
            [
                'viaCall could be marked @psalm-pure, with the _ purity for $it (Closure[_], Traversable[_], ...), to document what it may do and let Psalm enforce it, run with --alter --issues=MissingPureAnnotation to fix this',
                'viaCast could be marked @psalm-pure, with the _ purity for $it (Closure[_], Traversable[_], ...), to document what it may do and let Psalm enforce it, run with --alter --issues=MissingPureAnnotation to fix this',
            ],
            $this->getPureSuggestions($file_path),
        );
    }

    #[DataProvider('providerTracksTaints')]
    public function testReadingAPropertyOfAMixinIsNotCheckedAsACallOfTheGetter(bool $tracks_taints): void
    {
        $file_path = $this->addSuggestionFile(
            '<?php
                final class Data {
                    public string $name = "";
                }

                /** @mixin Data */
                final class Proxy {
                    /** @deprecated */
                    public function __get(string $name): string {
                        echo "read";
                        return $name;
                    }
                }

                function name(Proxy $proxy): string {
                    return $proxy->name;
                }',
        );

        if ($tracks_taints) {
            $this->project_analyzer->trackTaintedInputs();
        }

        $suggestions = $this->getPureSuggestions($file_path);

        self::assertCount(1, $suggestions);
        self::assertStringStartsWith('name could be marked @psalm-capabilities read-props', $suggestions[0]);
        self::assertNotContains(
            'DeprecatedMethod',
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    /**
     * @return array<string, array{bool}>
     * @psalm-pure
     */
    public static function providerTracksTaints(): array
    {
        return ['with taints' => [true], 'without taints' => [false]];
    }

    private function addSuggestionFile(string $code): string
    {
        $this->testConfig->throw_exception = false;
        $this->testConfig->suggest_purity_annotations = true;

        $file_path = self::$src_dir_path . 'somefile.php';
        $this->addFile($file_path, $code);

        return $file_path;
    }

    /**
     * @return list<string>
     */
    private function getPureSuggestions(string $file_path): array
    {
        $this->analyzeFile($file_path, new Context());
        $this->project_analyzer->consolidateAnalyzedData();

        $messages = array_column(
            array_filter(
                IssueBuffer::getIssuesDataForFile($file_path),
                static fn(IssueData $issue): bool => $issue->type === 'MissingPureAnnotation',
            ),
            'message',
        );
        sort($messages);

        return $messages;
    }
}
