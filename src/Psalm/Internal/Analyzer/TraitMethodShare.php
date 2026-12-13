<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use Amp\Serialization\NativeSerializer;
use PhpParser\Comment;
use PhpParser\Node;
use PhpParser\NodeFinder;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\MethodIdentifier;
use Psalm\Issue\CodeIssue;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type\Union;

use function array_keys;
use function array_map;
use function crc32;
use function explode;
use function get_object_vars;
use function in_array;
use function is_bool;
use function is_int;
use function is_string;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function preg_replace_callback;
use function serialize;
use function sort;
use function str_starts_with;
use function stripos;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;

/**
 * Experimental (`experimentalShareTraitAnalysis="true"`): the analysis of the body of a trait method is the same for
 * every class using the trait when the body never names the class (no `$this`, `self`, `static`, `parent`, ...):
 * only the ids of the method (`A::m` or `B::m`) and of the file being analyzed differ. The side effects of its
 * analysis for the first class (issues, code use edges, taint graph, type coverage) are recorded, and replayed for
 * the next ones with the ids renamed.
 *
 * Every sink a method analysis writes outside of its own scope records its calls in its `$trait_share_log` while a
 * recording runs; a new sink needs the same, or the replay leaves its writes out.
 *
 * @internal
 */
final class TraitMethodShare
{
    private const ISSUES = 0;
    private const CODE_USE = 1;
    private const TAINT = 2;
    private const ANALYZER = 3;
    private const FILE_REFERENCES = 4;

    private const MIXED_COUNTS = "\0mixed counts";

    private const CODEBASE_ARG = "\0codebase";

    private const DEPENDENT_FUNCTIONS = [
        'get_class', 'get_called_class', 'get_parent_class', 'get_object_vars', 'func_get_args', 'func_get_arg',
        'func_num_args', 'compact', 'extract', 'get_defined_vars', 'property_exists', 'method_exists',
        'is_callable', 'call_user_func', 'call_user_func_array', 'is_a', 'is_subclass_of', 'debug_backtrace',
    ];

    /** Issues of the visibility of a member, which depends on the class the code runs in */
    private const VISIBILITY_ISSUES = [
        'InaccessibleMethod', 'InaccessibleProperty', 'InaccessibleClassConstant', 'InternalMethod',
        'InternalProperty', 'InternalClass',
    ];

    private static bool $recording = false;

    /** Set when the analysis being recorded did something an analysis for another class would not redo */
    private static bool $unshareable = false;

    /** @var array<lowercase-string, bool> trait method id => whether its body and signature never name the class */
    private static array $independent = [];

    /**
     * @var array<string, array{user: string, method_id: string, root_file: string, deps: list<string>, log: string}>
     */
    private static array $recorded = [];

    private static int $replays = 0;

    /**
     * Forgets what was recorded, at the start of an analysis: the trait methods may have changed since the last one
     * of a long-running process
     */
    public static function reset(Codebase $codebase): void
    {
        self::stopRecording($codebase);
        self::$independent = [];
        self::$recorded = [];
        self::$replays = 0;
    }

    /** How many analyses were replayed since the last reset() */
    public static function getReplayCount(): int
    {
        return self::$replays;
    }

    /** Called by the analyses nested in the one recorded that later ones don't run again (they are cached) */
    public static function markUnshareable(): void
    {
        if (self::$recording) {
            self::$unshareable = true;
        }
    }

    /**
     * Before the analysis of a trait method for a class using it: returns true if it replayed the analysis recorded
     * for another class (the method is not to be analyzed), false if the method is to be analyzed as usual, or what
     * to pass to end() after its analysis, which is recorded.
     *
     * @return array{string, string, string, string, string, list{int, int}}|bool
     */
    public static function begin(
        Codebase $codebase,
        TraitAnalyzer $source,
        Node\Stmt\ClassMethod $stmt,
        Context $class_context,
        ClassLikeStorage $class_storage,
        string $cased_method_id,
        MethodIdentifier $actual_method_id,
        ?Context $global_context,
    ): array|bool {
        if (!$codebase->config->experimental_share_trait_analysis
            || self::$recording
            || IssueBuffer::isRecording()
            || $class_context->collect_initializations
            || $class_context->self === null
            || $stmt->stmts === null
            || strtolower($stmt->name->name) === '__construct'
            || $codebase->alter_code
            || $codebase->store_node_types
            || $codebase->collect_locations
            || ($class_storage->template_types ?? []) !== []
        ) {
            return false;
        }

        $trait_storage = $codebase->classlike_storage_provider->get($actual_method_id->fq_class_name);

        if (($trait_storage->template_types ?? []) !== []) {
            return false;
        }

        $actual_id_lc = strtolower((string) $actual_method_id);

        if (!(self::$independent[$actual_id_lc] ??= self::isIndependent($stmt))) {
            return false;
        }

        $key = $actual_id_lc . ' '
            . self::fingerprint($class_context, $class_storage, $global_context, strtolower($stmt->name->name));
        $user = $class_storage->name;
        $root_file_path = $source->getRootFilePath();
        $recorded = self::$recorded[$key] ?? null;

        if ($recorded === null) {
            self::startRecording($codebase);

            return [
                $key,
                $user,
                $cased_method_id,
                $root_file_path,
                $source->getFilePath(),
                $codebase->analyzer->getMixedCountsForFile($source->getFilePath()),
            ];
        }

        if ($recorded['log'] === ''
            || strtolower($recorded['user']) === strtolower($user)
            || !self::isUnrelatedToDependencies($codebase, $recorded['deps'], $recorded['user'], $user)
        ) {
            return false;
        }

        self::replay($codebase, self::rename($recorded, $cased_method_id, $root_file_path));
        self::$replays++;

        return true;
    }

    /**
     * After the analysis whose recording begin() started
     *
     * @param array{string, string, string, string, string, list{int, int}} $recording
     */
    public static function end(Codebase $codebase, array $recording): void
    {
        [$key, $user, $method_id, $root_file_path, $file_path, $mixed_before] = $recording;

        $log = [];

        foreach ([
            self::ISSUES => IssueBuffer::$trait_share_log,
            self::CODE_USE => $codebase->code_use_graph->trait_share_log,
            self::TAINT => $codebase->taint_flow_graph?->trait_share_log,
            self::ANALYZER => $codebase->analyzer->trait_share_log,
            self::FILE_REFERENCES => $codebase->file_reference_provider->trait_share_log,
        ] as $target => $calls) {
            foreach ($calls ?? [] as [$method, $args]) {
                $log[] = [
                    $target,
                    $method,
                    array_map(
                        static fn(mixed $arg): mixed => $arg instanceof Codebase ? self::CODEBASE_ARG : $arg,
                        $args,
                    ),
                ];
            }
        }

        $mixed_after = $codebase->analyzer->getMixedCountsForFile($file_path);

        if ($mixed_after !== $mixed_before) {
            $log[] = [
                self::ANALYZER,
                self::MIXED_COUNTS,
                [$file_path, $mixed_after[0] - $mixed_before[0], $mixed_after[1] - $mixed_before[1]],
            ];
        }

        $unshareable = self::$unshareable;
        self::stopRecording($codebase);

        $deps = [];

        foreach ($log as [$target, $method, $args]) {
            if ($target === self::CODE_USE && $method === 'addEdge' && is_string($args[1] ?? null)) {
                $owner = CodeUseGraph::getOwnerClass($args[1]);

                if ($owner !== null) {
                    $deps[$owner] = true;
                }
            }
        }

        self::$recorded[$key] = [
            'user' => $user,
            'method_id' => $method_id,
            'root_file' => $root_file_path,
            'deps' => array_keys($deps),
            'log' => $unshareable || self::namesClassInIssues($log, $user, $method_id)
                ? ''
                : (new NativeSerializer())->serialize($log),
        ];
    }

    /**
     * Stops the recording begin() started without keeping it, when the analysis was interrupted
     */
    public static function abort(Codebase $codebase): void
    {
        self::stopRecording($codebase);
    }

    private static function startRecording(Codebase $codebase): void
    {
        self::$recording = true;
        self::$unshareable = false;
        IssueBuffer::$trait_share_log = [];
        $codebase->code_use_graph->trait_share_log = [];
        $codebase->analyzer->trait_share_log = [];
        $codebase->file_reference_provider->trait_share_log = [];

        if ($codebase->taint_flow_graph !== null) {
            $codebase->taint_flow_graph->trait_share_log = [];
        }
    }

    private static function stopRecording(Codebase $codebase): void
    {
        self::$recording = false;
        self::$unshareable = false;
        IssueBuffer::$trait_share_log = null;
        $codebase->code_use_graph->trait_share_log = null;
        $codebase->analyzer->trait_share_log = null;
        $codebase->file_reference_provider->trait_share_log = null;

        if ($codebase->taint_flow_graph !== null) {
            $codebase->taint_flow_graph->trait_share_log = null;
        }
    }

    /**
     * An issue whose message names the class elsewhere than in the id of the method can't be renamed, and the
     * visibility of a member depends on the class
     *
     * @param list<array{int, string, list<mixed>}> $log
     * @psalm-capabilities read-props
     */
    private static function namesClassInIssues(array $log, string $user, string $method_id): bool
    {
        foreach ($log as [$target, , $args]) {
            if ($target !== self::ISSUES) {
                continue;
            }

            $issue = $args[0] ?? null;

            if (!$issue instanceof CodeIssue) {
                return true;
            }

            $issue_type = substr($issue::class, (int) strrpos($issue::class, '\\') + 1);

            if (in_array($issue_type, self::VISIBILITY_ISSUES, true)) {
                return true;
            }

            $message = (string) preg_replace('/' . preg_quote($method_id, '/') . '/i', '', $issue->message);

            if (preg_match('/(?<![\w\\\\])' . preg_quote($user, '/') . '(?![\w\\\\])/i', $message) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * The visibility of a member depends on the class the code runs in: the classes whose members the body uses
     * must be unrelated to both classes
     *
     * @param list<string> $deps
     * @psalm-capabilities read-props
     */
    private static function isUnrelatedToDependencies(Codebase $codebase, array $deps, string $a, string $b): bool
    {
        foreach ($deps as $dep) {
            if (!$codebase->classlike_storage_provider->has($dep)) {
                continue;
            }

            $dep_storage = $codebase->classlike_storage_provider->get($dep);

            if ($dep_storage->is_interface) {
                continue;
            }

            if ($dep_storage->is_trait) {
                return false;
            }

            foreach ([$a, $b] as $class) {
                if (strtolower($class) === $dep
                    || $codebase->classExtends($class, $dep)
                    || $codebase->classExtends($dep, $class)
                ) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * What else than its name the analysis of the body sees of the class using the trait
     *
     * @psalm-capabilities read-props
     */
    private static function fingerprint(
        Context $class_context,
        ClassLikeStorage $class_storage,
        ?Context $global_context,
        string $method_name_lc,
    ): string {
        $context_scalars = [];

        foreach (get_object_vars($class_context) as $name => $value) {
            if (($value === null || is_bool($value) || is_int($value) || is_string($value))
                && !in_array($name, ['self', 'parent', 'calling_method_id', 'calling_function_id'], true)
            ) {
                $context_scalars[$name] = $value;
            }
        }

        $vars = [];

        foreach ($class_context->vars_in_scope as $var_id => $type) {
            if (!str_starts_with($var_id, '$this')) {
                $vars[$var_id] = $type->getId();
            }
        }

        // a method overriding one of a parent or an interface is compared with it
        $overridden = [];

        foreach ($class_storage->overridden_method_ids[$method_name_lc] ?? [] as $overridden_id) {
            $overridden[] = (string) $overridden_id;
        }

        sort($overridden);

        return (string) crc32(serialize([
            $context_scalars,
            $vars,
            array_keys($class_context->constants),
            $global_context?->strict_types,
            $class_storage->capabilities,
            $class_storage->readonly,
            $class_storage->specialize_instance,
            $class_storage->suppressed_issues,
            $class_storage->is_enum,
            $overridden,
            $class_storage->template_extended_params === null
                ? null
                : array_map(
                    static fn(array $params): array => array_map(
                        static fn(Union $type): string => $type->getId(),
                        $params,
                    ),
                    $class_storage->template_extended_params,
                ),
        ]));
    }

    private static function isIndependent(Node\Stmt\ClassMethod $stmt): bool
    {
        $doc_comment = $stmt->getDocComment();

        if ($doc_comment !== null && self::docNamesClass($doc_comment->getText())) {
            return false;
        }

        $dependent = (new NodeFinder())->findFirst(
            [...$stmt->params, ...($stmt->returnType ? [$stmt->returnType] : []), ...($stmt->stmts ?? [])],
            static function (Node $node): bool {
                foreach ($node->getComments() as $comment) {
                    if ($comment instanceof Comment\Doc && self::docNamesClass($comment->getText())) {
                        return true;
                    }
                }

                if ($node instanceof Node\Expr\Variable) {
                    return !is_string($node->name) || $node->name === 'this' || $node->name === 'GLOBALS';
                }

                if ($node instanceof Node\Name || $node instanceof Node\Identifier) {
                    return in_array(strtolower($node->toString()), ['self', 'static', 'parent'], true);
                }

                if ($node instanceof Node\Scalar\MagicConst\Class_
                    || $node instanceof Node\Scalar\MagicConst\Method
                    || $node instanceof Node\Scalar\MagicConst\Function_
                    || $node instanceof Node\Stmt\Class_
                    || $node instanceof Node\Stmt\Function_
                    || $node instanceof Node\Stmt\Global_
                    || $node instanceof Node\Expr\Include_
                    || $node instanceof Node\Expr\Eval_
                ) {
                    return true;
                }

                // a callable string
                if ($node instanceof Node\Scalar\String_) {
                    return preg_match('/\b(self|static|parent)::/i', $node->value) === 1;
                }

                if ($node instanceof Node\Expr\FuncCall) {
                    return $node->name instanceof Node\Name
                        && in_array(strtolower($node->name->getLast()), self::DEPENDENT_FUNCTIONS, true);
                }

                return false;
            },
        );

        return $dependent === null;
    }

    /** @psalm-pure */
    private static function docNamesClass(string $doc): bool
    {
        return preg_match('/\b(self|static|parent)\b|\$this\b/i', $doc) === 1;
    }

    /**
     * The recorded log, with the ids of the method and of the file analyzed for the class that recorded it replaced
     * by those for another class, in every string it holds
     *
     * @param array{user: string, method_id: string, root_file: string, deps: list<string>, log: string} $recorded
     * @psalm-pure
     */
    private static function rename(array $recorded, string $method_id, string $root_file_path): string
    {
        $serialized = $recorded['log'];
        $from_method = $recorded['method_id'];
        $from_file = $recorded['root_file'];
        $method_pattern = '/(?<![\w\\\\])' . preg_quote($from_method, '/') . '(?!\w)/i';
        $to_parts = explode('::', $method_id, 2);
        $to_class = $to_parts[0];
        $to_method = $to_parts[1] ?? '';
        // ids are written cased (labels, messages) or lowercase (node ids)
        /**
         * @param array<array-key, string> $match
         * @psalm-pure
         */
        $replace = static function (array $match) use ($to_class, $to_method): string {
            $parts = explode('::', $match[0] ?? '', 2);
            $class = $parts[0];
            $method = $parts[1] ?? '';

            return ($class === strtolower($class) ? strtolower($to_class) : $to_class)
                . '::' . ($method === strtolower($method) ? strtolower($to_method) : $to_method);
        };

        $out = '';
        $length = strlen($serialized);
        $i = 0;

        while ($i < $length) {
            if (preg_match('/\G([sOEC]):(\d+):"/', $serialized, $m, 0, $i) !== 1) {
                $out .= $serialized[$i];
                $i++;
                continue;
            }

            $content_start = $i + strlen($m[0]);
            $content = substr($serialized, $content_start, (int) $m[2]);
            $i = $content_start + (int) $m[2];

            // class names of objects and enums are kept
            if ($m[1] !== 's') {
                $out .= $m[0] . $content;
                continue;
            }

            if (stripos($content, $from_method) !== false) {
                $content = (string) preg_replace_callback($method_pattern, $replace, $content);
            }

            if ($content === $from_file) {
                $content = $root_file_path;
            }

            $out .= 's:' . strlen($content) . ':"' . $content;
        }

        return $out;
    }

    private static function replay(Codebase $codebase, string $serialized): void
    {
        /** @var list<array{int, string, list<mixed>}> $log */
        $log = (new NativeSerializer())->unserialize($serialized);

        foreach ($log as [$target, $method, $args]) {
            $args = array_map(
                static fn(mixed $arg): mixed => $arg === self::CODEBASE_ARG ? $codebase : $arg,
                $args,
            );

            switch ($target) {
                case self::ISSUES:
                    if (isset($args[0]) && $args[0] instanceof CodeIssue) {
                        IssueBuffer::add($args[0], ($args[1] ?? false) === true);
                    }
                    break;
                case self::CODE_USE:
                    $codebase->code_use_graph->{$method}(...$args);
                    break;
                case self::TAINT:
                    $codebase->taint_flow_graph?->{$method}(...$args);
                    break;
                case self::ANALYZER:
                    if ($method === self::MIXED_COUNTS) {
                        if (isset($args[0], $args[1], $args[2])
                            && is_string($args[0])
                            && is_int($args[1])
                            && is_int($args[2])
                        ) {
                            [$old_mixed, $old_non_mixed] = $codebase->analyzer->getMixedCountsForFile($args[0]);
                            $codebase->analyzer->setMixedCountsForFile(
                                $args[0],
                                [$old_mixed + $args[1], $old_non_mixed + $args[2]],
                            );
                        }
                    } else {
                        $codebase->analyzer->{$method}(...$args);
                    }
                    break;
                case self::FILE_REFERENCES:
                    $codebase->file_reference_provider->{$method}(...$args);
                    break;
            }
        }
    }
}
