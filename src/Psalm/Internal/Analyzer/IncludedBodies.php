<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Closure;
use Psalm\Context;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\IssueBuffer;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_diff_key;
use function array_keys;
use function array_shift;
use function count;
use function is_array;

/**
 * The body of a function or method of a file that others include is analysed for each of them, as what it reads may
 * depend on the file that includes it. The questions the analysis asks about that file are recorded with their answers:
 * the body isn't analysed again for a file that gives the same ones.
 *
 * What reads the file including the code in another way than ask() ends the recording (see IncluderState).
 *
 * @internal
 */
final class IncludedBodies
{
    /** Beyond it, looking for the same answers costs more than it saves */
    private const MAX_ANALYSES = 50;

    /** The properties of types that memoize something, or that depend on the others */
    private const MEMOS = [
        'checked' => true,
        "\0Psalm\Type\Union\0id" => true,
        "\0Psalm\Type\Union\0exact_id" => true,
    ];

    /**
     * What each analysis of each body started with, the answers it got, in the order of the questions, and the types
     * the class then had for its properties without one
     *
     * @var array<string, list<array{array, array<string, array{Closure, bool, mixed}>, array<string, Union>}>>
     */
    private static array $analyses = [];

    /** @var ?array<string, array{Closure, bool, mixed}> null when no body is recorded */
    private static ?array $answers = null;

    /** @var list<Context|FileAnalyzer> */
    private static array $sealed = [];

    private static bool $is_answering = false;

    private static int $recording_count = 0;

    /**
     * Called with the id of each body that isn't analysed again and what analyses it, to check that it finds nothing
     *
     * @var ?Closure(string, Closure(): void): void
     */
    public static ?Closure $check = null;

    public static function clearCache(): void
    {
        self::endRecording();
        self::$analyses = [];
    }

    /**
     * Analyses the body, unless it was for a file giving the same answers
     *
     * @param Closure(): void $analyze
     */
    public static function analyze(
        string $body_id,
        SourceAnalyzer $source,
        Context $context,
        ?Context $global_context,
        Closure $analyze,
    ): void {
        if (self::$answers !== null || !self::isIncluded($source, $context)) {
            $analyze();

            return;
        }

        $file_analyzer = $source->getFileAnalyzer();
        $class_analyzer = $source instanceof ClassAnalyzer ? $source : null;
        $start = [
            $class_analyzer?->inferred_property_types,
            $global_context === null,
            DataFlowNode::$body_suffix,
            DataFlowNode::$location_suffix,
            DataFlowNode::$method_suffixes,
            // only the analysis of a constructor for the properties it initializes reads `analysed_closures`
            array_diff_key((array) $context, ['analysed_closures' => true]),
        ];

        // the analysis of the file itself counts the types it knows
        $inferred_property_types = $file_analyzer->getRootFilePath() !== $file_analyzer->getFilePath()
            ? self::findTypesInferredWithSameAnswers($body_id, $start, $file_analyzer, $global_context)
            : null;

        if ($inferred_property_types !== null) {
            if ($class_analyzer !== null) {
                $class_analyzer->inferred_property_types = $inferred_property_types;
            }

            if (self::$check !== null) {
                (self::$check)($body_id, $analyze);
            }

            return;
        }

        // recorded issues may be discarded
        if (IssueBuffer::isRecording()) {
            $analyze();

            return;
        }

        self::$answers = [];
        self::$recording_count++;
        self::$sealed = $global_context === null ? [$file_analyzer] : [$file_analyzer, $global_context];

        foreach (self::$sealed as $includer) {
            $includer->seal();
        }

        try {
            $analyze();

            if (self::$answers !== null) {
                self::$analyses[$body_id][] = [
                    $start,
                    self::$answers,
                    $class_analyzer->inferred_property_types ?? [],
                ];

                if (count(self::$analyses[$body_id]) > self::MAX_ANALYSES) {
                    array_shift(self::$analyses[$body_id]);
                }
            }
        } finally {
            self::endRecording();
        }
    }

    /**
     * Asks the file including the code being analysed. $question names all that the answer depends on beside $includer.
     *
     * @template TIncluder of Context|FileAnalyzer|null
     * @template TAnswer
     * @param TIncluder $includer
     * @param Closure(TIncluder): TAnswer $answer
     * @return TAnswer
     */
    public static function ask(string $question, Context|FileAnalyzer|null $includer, Closure $answer): mixed
    {
        $unsealed = $includer?->getUnsealed();

        if ($unsealed === null || self::$answers === null) {
            return $answer($includer);
        }

        if (!isset(self::$answers[$question])) {
            self::$is_answering = true;

            try {
                $given = $answer($unsealed);
            } finally {
                self::$is_answering = false;
            }

            // answering read the sealed object
            if (self::$answers === null) {
                return $given;
            }

            self::$answers[$question] = [$answer, $includer instanceof Context, $given];
        }

        return self::$answers[$question][2];
    }

    /**
     * To call before reading, outside of FileAnalyzer and Context, what depends on the file including the code being
     * analysed: unless it answers a question, the body is analysed for each file
     */
    public static function noteRead(): void
    {
        if (!self::$is_answering) {
            self::endRecording();
        }
    }

    public static function endRecording(): void
    {
        self::$answers = null;
        $sealed = self::$sealed;
        self::$sealed = [];

        foreach ($sealed as $includer) {
            $includer->unseal();
        }
    }

    /**
     * What to key a memo by when it depends on the file including the code: a body asks its own questions
     */
    public static function getMemoKey(SourceAnalyzer $source): string
    {
        return (self::$answers !== null ? self::$recording_count : $source->getRootFilePath())
            . "\0" . $source->getFilePath();
    }

    private static function isIncluded(SourceAnalyzer $source, Context $context): bool
    {
        $codebase = $source->getCodebase();
        $dispatcher = $codebase->config->eventDispatcher;
        $file_path = $source->getFilePath();

        return !$codebase->alter_code
            && !$codebase->store_node_types
            && !$context->collect_initializations
            // analysed as if no file included the one of the trait
            && !$source instanceof TraitAnalyzer
            // plugins may keep something of each file for the code or the files analysed after it
            && $dispatcher->before_file_checks === []
            && $dispatcher->after_file_checks === []
            // the scan does not know every include: one with a computed path is only found by the analysis
            && ($source->getRootFilePath() !== $file_path
                || $codebase->file_storage_provider->get($file_path)->required_by_file_paths);
    }

    /**
     * @return ?array<string, Union> null if no analysis of the body started the same and got the same answers
     */
    private static function findTypesInferredWithSameAnswers(
        string $body_id,
        array $start,
        FileAnalyzer $file_analyzer,
        ?Context $global_context,
    ): ?array {
        foreach (self::$analyses[$body_id] ?? [] as [$earlier_start, $answers, $inferred_property_types]) {
            if (!self::isSame($earlier_start, $start)) {
                continue;
            }

            foreach ($answers as [$answer, $asks_context, $earlier_answer]) {
                // the questions before are answered as they were: the analysis would ask this one
                if (!self::isSame($earlier_answer, $answer($asks_context ? $global_context : $file_analyzer))) {
                    continue 2;
                }
            }

            return $inferred_property_types;
        }

        return null;
    }

    /**
     * Whether nothing distinguishes the values: objects other than types and data-flow nodes are only the same as
     * themselves
     */
    private static function isSame(mixed $value, mixed $other): bool
    {
        if ($value === $other) {
            return true;
        }

        // the code of an included file makes new nodes, with the same ids, for each file including it
        if ($value instanceof DataFlowNode && $other instanceof DataFlowNode) {
            return $value->id === $other->id && $value->taints === $other->taints;
        }

        if ($value instanceof TypeNode && $other instanceof TypeNode && $value::class === $other::class) {
            $value = array_diff_key((array) $value, self::MEMOS);
            $other = array_diff_key((array) $other, self::MEMOS);
        }

        if (!is_array($value) || !is_array($other) || array_keys($value) !== array_keys($other)) {
            return false;
        }

        foreach ($value as $key => $item) {
            if (!self::isSame($item, $other[$key])) {
                return false;
            }
        }

        return true;
    }
}
