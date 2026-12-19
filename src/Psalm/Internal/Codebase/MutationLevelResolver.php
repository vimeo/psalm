<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeFinder;
use Psalm\CodeLocation;
use Psalm\Codebase;
use Psalm\Internal\Analyzer\FunctionLikeAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\FileManipulation\FunctionDocblockManipulator;
use Psalm\Issue\MissingPureAnnotation;
use Psalm\IssueBuffer;
use Psalm\Storage\Capabilities;
use Throwable;

use function array_keys;
use function array_map;
use function array_pop;
use function implode;

/**
 * Infers the level of mutations (purity) of every analysed function-like once
 * the whole codebase has been analysed.
 *
 * During analysis, each function-like records the mutations it performs itself
 * and the unannotated project function-likes it calls (see
 * {@see \Psalm\Internal\Analyzer\SourceAnalyzer::signalMutationOnlyInferred()}).
 * The final level of a function-like is the maximum of its own level and of the
 * final levels of its callees, which is computed here as a fixpoint over the
 * call graph, so that call chains in any order and recursive cycles (direct,
 * mutual, or through closures) all converge.
 *
 * @psalm-import-type CapabilitySet from Capabilities
 * @psalm-type MutationInfo = array{
 *     intrinsic?: CapabilitySet,
 *     allowed?: CapabilitySet,
 *     callees: array<string, bool>,
 *     default_intrinsic?: CapabilitySet,
 *     default_callees: array<string, bool>,
 *     location?: CodeLocation,
 *     file: string,
 *     cased_name: string,
 *     suppressed_issues: array<int, string>,
 *     class: ?string,
 *     start?: int,
 *     fresh: bool,
 *     report?: bool,
 *     wildcards?: array<string, list<string>>,
 *     restriction?: array{
 *         checked?: bool,
 *         span?: ?int,
 *         declared?: bool,
 *         enclosing?: ?string,
 *         uses?: array<int, array{int, string}>,
 *         virtual?: array<string, bool>,
 *         receivers?: array<string, int>,
 *         this_callees?: array<string, true>,
 *         callee_sites?: array<string, int>,
 *         global_receiver_sites?: array<string, int>,
 *         suppressed?: array<int, array<array-key, string>>,
 *         unsuppressed?: array<string, int>
 *     }
 * }
 * @internal
 */
final class MutationLevelResolver
{
    /**
     * Computes the final mutation level of every function-like with recorded
     * mutation info: node id => level.
     *
     * @param array<string, MutationInfo> $infos
     * @return array<string, CapabilitySet> node id => bitmask of {@see Capabilities} constants
     * @psalm-pure
     */
    public static function resolveLevels(array $infos): array
    {
        $levels = [];

        /** @var array<string, array<string, true>> callee => callers */
        $callers = [];

        /** @var array<string, array<string, true>> callee => function-likes calling it in a default value */
        $default_callers = [];

        /** @var array<string, true> the function-likes whose parameter default values must be checked */
        $default_checks = [];

        foreach ($infos as $node_id => $info) {
            // a record made for the capability restrictions only (see FunctionLikeAnalyzer) tells nothing of the level
            $levels[$node_id] = $info['intrinsic'] ?? Capabilities::ALL;

            foreach ($info['callees'] as $callee_id => $_) {
                $callers[$callee_id][$node_id] = true;
            }

            foreach ($info['default_callees'] as $callee_id => $_) {
                $default_callers[$callee_id][$node_id] = true;
            }

            if (($info['default_intrinsic'] ?? Capabilities::NONE) !== Capabilities::NONE
                || $info['default_callees'] !== []
            ) {
                $default_checks[$node_id] = true;
            }
        }

        $queue = array_keys($infos);

        while (true) {
            self::propagate($infos, $callers, $default_callers, $levels, $queue, $default_checks);

            if (!$default_checks) {
                return $levels;
            }

            $checks = $default_checks;
            $default_checks = [];

            // the parameter default values of an annotated function-like may only do what its
            // annotation gives them (see FunctionLikeAnalyzer::getParamDefaultCapabilities()):
            // one whose defaults need more can't be annotated, so it stays impure
            foreach ($checks as $node_id => $_) {
                if ($levels[$node_id] === Capabilities::ALL) {
                    continue;
                }

                $info = $infos[$node_id];
                $default_level = $info['default_intrinsic'] ?? Capabilities::NONE;

                foreach ($info['default_callees'] as $callee_id => $internal_mutations_ok) {
                    $callee_level = $levels[$callee_id] ?? Capabilities::ALL;

                    $default_level |= $internal_mutations_ok
                        ? $callee_level & ~Capabilities::RECEIVER_LOCAL
                        : $callee_level;
                }

                if (!Capabilities::allowsAnyOf(
                    FunctionLikeAnalyzer::getParamDefaultCapabilities(Capabilities::toNamedLevel($levels[$node_id])),
                    $default_level,
                )) {
                    $levels[$node_id] = Capabilities::ALL;

                    foreach ($callers[$node_id] ?? [] as $caller_id => $_) {
                        $queue[] = $caller_id;
                    }

                    $default_checks += $default_callers[$node_id] ?? [];
                }
            }
        }
    }

    /**
     * Propagates the levels of the callees to their callers until a fixpoint is reached, queueing
     * a new check of the default values calling a function-like whose level changed.
     *
     * @param array<string, MutationInfo> $infos
     * @param array<string, array<string, true>> $callers
     * @param array<string, array<string, true>> $default_callers
     * @param array<string, CapabilitySet> $levels
     * @param list<string> $queue
     * @param array<string, true> $default_checks
     * @param-out list<never> $queue
     * @psalm-capabilities write-refs
     */
    private static function propagate(
        array $infos,
        array $callers,
        array $default_callers,
        array &$levels,
        array &$queue,
        array &$default_checks,
    ): void {
        while ($queue) {
            $node_id = array_pop($queue);
            $level = $levels[$node_id];

            foreach ($infos[$node_id]['callees'] as $callee_id => $internal_mutations_ok) {
                // a callee that was never analysed (e.g. skipped) could do anything
                $callee_level = $levels[$callee_id] ?? Capabilities::ALL;

                if ($internal_mutations_ok) {
                    // what the callee does to its own instance doesn't leak to the caller
                    $callee_level &= ~Capabilities::RECEIVER_LOCAL;
                }

                $level |= $callee_level;
            }

            if (!Capabilities::equals($level, $levels[$node_id])) {
                // levels only ever increase and are bounded, so this terminates even with cycles
                $levels[$node_id] = $level;

                foreach ($callers[$node_id] ?? [] as $caller_id => $_) {
                    $queue[] = $caller_id;
                }

                $default_checks += $default_callers[$node_id] ?? [];
            }
        }
    }

    /**
     * When suggesting purity annotations is enabled, resolves the mutation levels of the code
     * analysed in this run, reports function-likes that could be marked with a stricter purity
     * annotation and queues the annotation fixes when running with `--alter`.
     */
    public static function resolve(ProjectAnalyzer $project_analyzer): void
    {
        $codebase = $project_analyzer->getCodebase();

        if (!$project_analyzer->suggestsPurityAnnotations()) {
            return;
        }

        $graph = $codebase->code_use_graph;

        $infos = $graph->getMutationInfo();

        if (!$infos) {
            return;
        }

        $levels = $graph->getMutationLevels();

        foreach ($infos as $node_id => $info) {
            $level = $levels[$node_id];

            if ($info['class'] !== null) {
                $codebase->analyzer->addMutableClass($info['class'], $level);
            }

            if (!$info['fresh']) {
                // analysed in a previous run: its issues come from the cache
                continue;
            }

            $graph->markMutationInfoStale($node_id);

            // suggestions are made at the granularity of the named purity levels: only when a
            // stricter one than the current annotation applies
            $level = Capabilities::toNamedLevel($level);

            if (!($info['report'] ?? false)
                || !isset($info['location'])
                || !Capabilities::allowsAnyOf($info['allowed'] ?? Capabilities::ALL, $level)
                || Capabilities::equals($level, Capabilities::toNamedLevel($info['allowed'] ?? Capabilities::ALL))
            ) {
                continue;
            }

            // the parameters whose closures it calls, and whose iterables and objects it uses,
            // that would take the `_` purity: where, by parameter
            $wildcards = $info['wildcards'] ?? [];

            IssueBuffer::maybeAdd(
                new MissingPureAnnotation(
                    $info['cased_name'] . ' could be marked @' . Capabilities::toFunctionAnnotation($level)
                    . ($wildcards
                        ? ', with the _ purity for ' . implode(', ', array_map(
                            static fn(string $param): string => '$' . $param,
                            array_keys($wildcards),
                        )) . ' (Closure[_], Traversable[_], ...),'
                        : '')
                    . ' ' . $project_analyzer->getPuritySuggestionReason()
                    . ', run with --alter --issues=MissingPureAnnotation to fix this',
                    $info['location'],
                ),
                $info['suppressed_issues'],
            );

            if ($codebase->shouldFixIssueType(
                'MissingPureAnnotation',
                $info['file'],
                $info['suppressed_issues'],
            )) {
                $file_path = $info['file'];

                $stmt = self::findFunctionLike($codebase, $file_path, $info['start'] ?? 0);

                if ($stmt !== null) {
                    $manipulator = FunctionDocblockManipulator::getForFunction(
                        $project_analyzer,
                        $file_path,
                        $stmt,
                    );

                    $manipulator->setCapabilities($level);
                    $manipulator->addPurityWildcards($wildcards);
                }
            }
        }
    }

    /**
     * Finds the function-like starting at the given offset.
     */
    private static function findFunctionLike(
        Codebase $codebase,
        string $file_path,
        int $start_pos,
    ): Closure|Function_|ClassMethod|ArrowFunction|null {
        try {
            $stmts = $codebase->getStatementsForFile($file_path);
        } catch (Throwable) {
            return null;
        }

        $finder = new NodeFinder();

        $node = $finder->findFirst(
            $stmts,
            static fn(Node $node): bool => $node instanceof FunctionLike
                && (int) $node->getAttribute('startFilePos') === $start_pos,
        );

        if ($node instanceof Function_
            || $node instanceof ClassMethod
            || $node instanceof Closure
            || $node instanceof ArrowFunction
        ) {
            return $node;
        }

        return null;
    }
}
