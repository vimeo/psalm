<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Closure;
use Psalm\Context;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Internal\Incremental\ReadRecorder;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\IssueBuffer;
use Psalm\Type\TypeNode;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_shift;
use function count;
use function is_array;
use function strtolower;

use const ARRAY_FILTER_USE_BOTH;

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

    /** @var array<string, array{Closure, bool, mixed}> the last answer to each question, for the bodies to share it */
    private static array $last_answers = [];

    /** @var list<Context|FileAnalyzer> */
    private static array $sealed = [];

    private static bool $is_answering = false;

    private static int $recording_count = 0;

    private static ?array $new_context_state = null;

    /** @var array<string, bool> whether the scan knows a file including each file */
    private static array $included_files = [];

    /**
     * Called with the id of each body that isn't analysed again and what analyses it, to check that it finds nothing
     *
     * @var ?Closure(string, Closure(): void): void
     */
    public static ?Closure $check = null;

    /** @psalm-capabilities write-globals */
    public static function clearCache(): void
    {
        self::$analyses = [];
        self::$last_answers = [];
        self::$included_files = [];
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
            self::forgetAnalysesBeforeFixes($body_id, $source);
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
            self::getState($context),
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

        self::forgetAnalysesBeforeFixes($body_id, $source);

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
            $answers = self::getAnswers();

            if ($answers !== null) {
                self::$analyses[$body_id][] = [
                    $start,
                    $answers,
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
     * To call before each analysis of the body: the last one decides on its fixes, an earlier one can't stand for it
     */
    private static function forgetAnalysesBeforeFixes(string $body_id, SourceAnalyzer $source): void
    {
        if ($source->getCodebase()->alter_code) {
            unset(self::$analyses[$body_id]);
        }
    }

    /** @psalm-capabilities read-globals */
    public static function isRecording(): bool
    {
        return self::$answers !== null;
    }

    /**
     * Asks the file including the code being analysed. $question names all that the answer depends on beside $includer.
     *
     * @template TIncluder of Context|FileAnalyzer|null
     * @template TAnswer
     * @psalm-purity-template P
     * @param TIncluder $includer
     * @param Closure[P](TIncluder): TAnswer $answer
     * @return TAnswer
     * @psalm-capabilities read-props|write-props|read-globals|write-globals
     * @psalm-purity-from-template P
     */
    public static function ask(string $question, Context|FileAnalyzer|null $includer, Closure $answer): mixed
    {
        /** @var ?TIncluder $unsealed */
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
            if (self::getAnswers() === null) {
                return $given;
            }

            if (!isset(self::$last_answers[$question])
                || !self::isSame(self::$last_answers[$question][2], $given)
            ) {
                self::$last_answers[$question] = [$answer, $includer instanceof Context, $given];
            }

            self::$answers[$question] = self::$last_answers[$question];
        }

        /** @var TAnswer */
        return self::$answers[$question][2];
    }

    /**
     * To call before reading, outside of FileAnalyzer and Context, what depends on the file including the code being
     * analysed: unless it answers a question, the body is analysed for each file
     *
     * @psalm-capabilities read-props|write-props|read-globals|write-globals
     */
    public static function noteRead(): void
    {
        if (!self::$is_answering) {
            self::endRecording();
        }
    }

    /** @psalm-capabilities read-props|write-props|read-globals|write-globals */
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

    /**
     * The properties of the context that a new one doesn't have the same
     */
    private static function getState(Context $context): array
    {
        $new_state = self::$new_context_state ??= (array) new Context();
        $state = array_filter(
            (array) $context,
            static fn(mixed $value, int|string $name): bool => $value !== $new_state[$name],
            ARRAY_FILTER_USE_BOTH,
        );
        // only the analysis of a constructor for the properties it initializes reads it
        unset($state['analysed_closures']);

        return $state;
    }

    /**
     * @return ?array<string, array{Closure, bool, mixed}>
     * @psalm-capabilities read-globals
     */
    private static function getAnswers(): ?array
    {
        return self::$answers;
    }

    private static function isIncluded(SourceAnalyzer $source, Context $context): bool
    {
        $codebase = $source->getCodebase();
        $dispatcher = $codebase->config->eventDispatcher;
        $file_path = $source->getFilePath();
        $file_storage_provider = $codebase->file_storage_provider;

        return !$codebase->store_node_types
            && !$context->collect_initializations
            // analysed as if no file included the one of the trait
            && !$source instanceof TraitAnalyzer
            // plugins may keep something of each file for the code or the files analysed after it
            && $dispatcher->before_file_checks === []
            && $dispatcher->after_file_checks === []
            // the scan does not know every include: one with a computed path is only found by the analysis
            && ($source->getRootFilePath() !== $file_path
                || self::$included_files[$file_path] ??= self::hasIncluder($file_storage_provider, $file_path));
    }

    /**
     * Whether a file includes this one, and doesn't only use its classes
     */
    private static function hasIncluder(FileStorageProvider $file_storage_provider, string $file_path): bool
    {
        $file_path_lc = strtolower($file_path);
        ReadRecorder::includers($file_path);

        return array_any(
            $file_storage_provider->get($file_path)->required_by_file_paths,
            static fn(string $includer_path): bool => $file_storage_provider->has($includer_path)
                && isset($file_storage_provider->get($includer_path)->required_file_paths[$file_path_lc]),
        );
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

            foreach ($answers as $earlier) {
                // the questions before are answered as they were: the analysis would ask this one
                if (!self::isSame($earlier[2], $earlier[0]($earlier[1] ? $global_context : $file_analyzer))) {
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
     *
     * @psalm-capabilities read-props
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

        return is_array($value)
            && is_array($other)
            && array_keys($value) === array_keys($other)
            && array_all(
                $value,
                static fn(mixed $item, int|string $key): bool => self::isSame($item, $other[$key]),
            );
    }
}
