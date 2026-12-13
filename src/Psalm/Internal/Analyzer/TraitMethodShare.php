<?php

declare(strict_types=1);

namespace Psalm\Internal\Analyzer;

use PhpParser\Comment;
use PhpParser\Node;
use PhpParser\NodeFinder;
use Psalm\Codebase;
use Psalm\Context;
use Psalm\Internal\Codebase\CodeUseGraph;
use Psalm\Internal\MethodIdentifier;
use Psalm\IssueBuffer;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Type\Union;

use function array_keys;
use function file_put_contents;
use function get_object_vars;
use function getenv;
use function hrtime;
use function in_array;
use function is_bool;
use function is_int;
use function is_string;
use function json_encode;
use function preg_match;
use function preg_quote;
use function preg_replace_callback;
use function register_shutdown_function;
use function serialize;
use function str_starts_with;
use function stripos;
use function strlen;
use function strtolower;
use function substr;
use function unserialize;

use const FILE_APPEND;

/**
 * The analysis of the body of a trait method is the same for every class using the trait when the body never names
 * the class (no `$this`, `self`, `static`, `parent`, ...): only the ids of the method (`A::m` or `B::m`) and of the
 * file being analyzed differ. The side effects of the analysis for the first class using it (issues, code use edges,
 * taint graph, type coverage) are recorded, and replayed for the next ones with the ids renamed.
 *
 * Diagnostic prototype gated by the environment variable PSALM_TRAIT_SHARE: `share` replays, `verify` analyzes for
 * real and logs where the replay would differ (to PSALM_TRAIT_SHARE_LOG).
 *
 * @internal
 */
final class TraitMethodShare
{
    public const ISSUES = 0;
    public const CODE_USE = 1;
    public const TAINT = 2;
    public const ANALYZER = 3;
    public const FILE_REFERENCES = 4;
    public const METHODS = 5;

    private const CODEBASE_ARG = "\0codebase";

    private const DEPENDENT_FUNCTIONS = [
        'get_class', 'get_called_class', 'get_parent_class', 'get_object_vars', 'func_get_args', 'func_get_arg',
        'func_num_args', 'compact', 'extract', 'get_defined_vars', 'property_exists', 'method_exists',
        'is_callable', 'call_user_func', 'call_user_func_array', 'is_a', 'is_subclass_of', 'debug_backtrace',
    ];

    private const VISIBILITY_ISSUES = [
        'InaccessibleMethod', 'InaccessibleProperty', 'InaccessibleClassConstant', 'InternalMethod',
        'InternalProperty', 'InternalClass',
    ];

    /** @var list<array{int, string, list<mixed>}>|null the side effects of the analysis being recorded */
    public static ?array $log = null;

    /** Set when the analysis being recorded did something an analysis for another class would not redo */
    public static bool $unshareable = false;

    private static ?string $mode = null;

    /** @var array<string, bool> trait method id => whether its body and signature never name the using class */
    private static array $independent = [];

    /**
     * @var array<string, array{user: string, method_id: string, root_file: string, deps: list<string>, log: string}>
     */
    private static array $recorded = [];

    /** @var array<string, int> */
    private static array $stats = [];

    private static function mode(): string
    {
        if (self::$mode === null) {
            $mode = getenv('PSALM_TRAIT_SHARE');
            self::$mode = $mode === 'share' || $mode === 'verify' ? $mode : '';

            if (self::$mode !== '' && getenv('PSALM_TRAIT_SHARE_LOG') !== false) {
                register_shutdown_function(static function (): void {
                    self::writeLog(['stats' => self::$stats]);
                });
            }
        }

        return self::$mode;
    }

    /** @param list<mixed> $args */
    public static function record(int $target, string $method, array $args): void
    {
        foreach ($args as $i => $arg) {
            if ($arg instanceof Codebase) {
                $args[$i] = self::CODEBASE_ARG;
            }
        }

        self::$log[] = [$target, $method, $args];
    }

    /** Called by analyses nested in the one recorded that are not run again for the next classes (lazy, cached) */
    public static function markUnshareable(): void
    {
        if (self::$log !== null) {
            self::$unshareable = true;
        }
    }

    /**
     * Before the analysis of a trait method for a class using it: replays the analysis recorded for another class
     * and returns null, or starts recording and returns the key to pass to end()
     *
     * @return array{string, string, string, string, float, ?string, string, list{int, int}}|false|null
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
        string $root_file_path,
    ): array|false|null {
        if (self::mode() === '' || self::$log !== null || IssueBuffer::isRecording()) {
            return false;
        }

        if ($class_context->collect_initializations
            || $class_context->self === null
            || $stmt->stmts === null
            || strtolower($stmt->name->name) === '__construct'
            || $codebase->alter_code
            || $codebase->store_node_types
            || $codebase->collect_locations
            || $class_storage->template_types
        ) {
            return false;
        }

        $trait_storage = $codebase->classlike_storage_provider->get($actual_method_id->fq_class_name);

        if ($trait_storage->template_types) {
            return false;
        }

        $actual_id_lc = strtolower((string) $actual_method_id);

        if (!(self::$independent[$actual_id_lc] ??= self::isIndependent($stmt))) {
            self::$stats['dependent']  = (self::$stats['dependent'] ?? 0) + 1;
            return false;
        }

        $key = $actual_id_lc . ' ' . self::fingerprint($class_context, $class_storage, $global_context, strtolower($stmt->name->name));
        $user = $class_storage->name;
        $method_id = $cased_method_id;
        $recorded = self::$recorded[$key] ?? null;

        if ($recorded !== null
            && $recorded['log'] !== ''
            && strtolower($recorded['user']) !== strtolower($user)
            && self::isUnrelatedToDependencies($codebase, $recorded['deps'], $recorded['user'], $user)
        ) {
            $renamed = self::rename($recorded['log'], $recorded, $user, $method_id, $root_file_path);

            if (self::$mode === 'share') {
                $t0 = hrtime(true);
                self::replay($codebase, $renamed);
                self::$stats['replayed'] = (self::$stats['replayed'] ?? 0) + 1;
                self::$stats['replay_us'] = (self::$stats['replay_us'] ?? 0) + (int) ((hrtime(true) - $t0) / 1000);

                return null;
            }

            self::$log = [];
            self::$unshareable = false;

            return [$key, $user, $method_id, $root_file_path, (float) hrtime(true), $renamed,
                $source->getFilePath(), $codebase->analyzer->getMixedCountsForFile($source->getFilePath())];
        }

        if ($recorded !== null) {
            self::$stats['not_shared'] = (self::$stats['not_shared'] ?? 0) + 1;

            return false;
        }

        self::$log = [];
        self::$unshareable = false;

        return [$key, $user, $method_id, $root_file_path, (float) hrtime(true), null,
            $source->getFilePath(), $codebase->analyzer->getMixedCountsForFile($source->getFilePath())];
    }

    /**
     * After the analysis begin() started recording
     *
     * @param array{string, string, string, string, float, ?string, string, list{int, int}} $recording
     */
    public static function end(Codebase $codebase, array $recording): void
    {
        [$key, $user, $method_id, $root_file_path, $t0, $expected, $file_path, $mixed_before] = $recording;
        $log = self::$log ?? [];
        $mixed_after = $codebase->analyzer->getMixedCountsForFile($file_path);

        if ($mixed_after !== $mixed_before) {
            $log[] = [self::ANALYZER, 'addMixedCounts', [$file_path, $mixed_after[0] - $mixed_before[0],
                $mixed_after[1] - $mixed_before[1]]];
        }

        $unshareable = self::$unshareable;
        self::$log = null;
        self::$unshareable = false;

        $serialized = $unshareable || self::namesClassInIssues($log, $user, $method_id) ? '' : serialize($log);

        if ($expected !== null) {
            // verify mode: compare with what the replay would have done
            self::$stats['verified'] = (self::$stats['verified'] ?? 0) + 1;
            self::$stats['verified_us'] = (self::$stats['verified_us'] ?? 0) + (int) ((hrtime(true) - $t0) / 1000);

            if ($serialized !== $expected) {
                // the replay may add again what the first analysis built once for every later one (a memo, an
                // issue already emitted): only what the real analysis did and the replay would not is a mismatch
                $expected_log = $unshareable ? [] : (array) unserialize($expected);
                $expected_keys = [];

                foreach ($expected_log as $entry) {
                    $expected_keys[self::entryKey($entry)] = true;
                }

                $missing = [];

                foreach ($log as $i => $entry) {
                    if (!isset($expected_keys[self::entryKey($entry)])) {
                        $missing[] = ['at' => $i, 'actual' => self::describe($entry)];

                        if (count($missing) > 5) {
                            break;
                        }
                    }
                }

                if ($missing !== [] || $unshareable) {
                    self::$stats['mismatch'] = (self::$stats['mismatch'] ?? 0) + 1;
                    self::writeLog(['mismatch' => $method_id, 'unshareable' => $unshareable,
                        'actual_n' => count($log), 'expected_n' => count($expected_log), 'missing' => $missing]);
                } else {
                    self::$stats['superset'] = (self::$stats['superset'] ?? 0) + 1;
                }
            }
            return;
        }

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
            'log' => $serialized,
        ];

        self::$stats['recorded'] = (self::$stats['recorded'] ?? 0) + 1;
        self::$stats['recorded_us'] = (self::$stats['recorded_us'] ?? 0) + (int) ((hrtime(true) - $t0) / 1000);

        if ($serialized === '') {
            self::$stats['recorded_unshareable'] = (self::$stats['recorded_unshareable'] ?? 0) + 1;
        }
    }

    /** @param array{int, string, list<mixed>} $entry */
    private static function entryKey(array $entry): string
    {
        [$target, $method, $args] = $entry;

        if ($target === self::ISSUES && $args[0] instanceof \Psalm\Issue\CodeIssue) {
            $issue = $args[0];

            return 'issue ' . $issue::class . ' ' . $issue->getShortLocation() . ':'
                . $issue->code_location->getColumn() . ' ' . ($issue->dupe_key ?? '') . ' ' . $issue->message;
        }

        return serialize($entry);
    }

    private static function describe(mixed $entry): string
    {
        $s = serialize($entry);

        return strlen($s) > 600 ? substr($s, 0, 600) . '...' : $s;
    }

    /** @param array<string, mixed> $data */
    private static function writeLog(array $data): void
    {
        $file = getenv('PSALM_TRAIT_SHARE_LOG');

        if ($file !== false && $file !== '') {
            $data['pid'] = getmypid();
            file_put_contents($file, json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n", FILE_APPEND);
        }
    }

    /**
     * An issue whose message names the class otherwise than in the id of the method can't be renamed
     *
     * @param list<array{int, string, list<mixed>}> $log
     */
    private static function namesClassInIssues(array $log, string $user, string $method_id): bool
    {
        foreach ($log as [$target, , $args]) {
            if ($target !== self::ISSUES) {
                continue;
            }

            $issue = $args[0];

            if (!$issue instanceof \Psalm\Issue\CodeIssue) {
                return true;
            }

            $short_type = substr($issue::class, (int) strrpos($issue::class, '\\') + 1);

            if (in_array($short_type, self::VISIBILITY_ISSUES, true)) {
                return true;
            }

            $message = (string) preg_replace('/' . preg_quote($method_id, '/') . '/i', '', $issue->message);

            if (stripos($message, $user) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Visibility depends on the class the code runs in: the classes whose members the body uses must be unrelated
     * to both classes
     *
     * @param list<string> $deps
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

    private static function fingerprint(
        Context $class_context,
        ClassLikeStorage $class_storage,
        ?Context $global_context,
        string $method_name_lc,
    ): string {
        $overridden = [];

        foreach ($class_storage->overridden_method_ids[$method_name_lc] ?? [] as $overridden_id) {
            $overridden[] = (string) $overridden_id;
        }

        sort($overridden);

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

        return (string) crc32(serialize([
            $context_scalars,
            $vars,
            array_keys($class_context->constants),
            $global_context === null ? null : $global_context->strict_types,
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
        $finder = new NodeFinder();

        if ($stmt->getDocComment() !== null && self::docNamesClass($stmt->getDocComment()->getText())) {
            return false;
        }

        $dependent = $finder->findFirst(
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

    private static function docNamesClass(string $doc): bool
    {
        return preg_match('/\b(self|static|parent)\b|\$this\b/i', $doc) === 1;
    }

    /**
     * @param array{user: string, method_id: string, root_file: string, deps: list<string>, log: string} $recorded
     */
    private static function rename(
        string $serialized,
        array $recorded,
        string $user,
        string $method_id,
        string $root_file_path,
    ): string {
        $from_method = $recorded['method_id'];
        $from_file = $recorded['root_file'];
        $method_pattern = '/(?<![\w\\\\])' . preg_quote($from_method, '/') . '(?!\w)/i';
        [$to_class, $to_method] = explode('::', $method_id, 2);
        $rename_file = $from_file !== $root_file_path;

        $out = '';
        $length = strlen($serialized);
        $i = 0;

        while ($i < $length) {
            if (preg_match('/\G([sOEC]):(\d+):"/', $serialized, $m, 0, $i) !== 1) {
                $out .= $serialized[$i];
                $i++;
                continue;
            }

            $kind = $m[1];
            $n = (int) $m[2];
            $content_start = $i + strlen($m[0]);
            $content = substr($serialized, $content_start, $n);
            $i = $content_start + $n;

            if ($kind !== 's') {
                $out .= $m[0] . $content;
                continue;
            }

            if (stripos($content, $from_method) !== false) {
                $content = (string) preg_replace_callback(
                    $method_pattern,
                    static function (array $match) use ($to_class, $to_method): string {
                        [$class, $method] = explode('::', $match[0], 2);

                        return ($class === strtolower($class) ? strtolower($to_class) : $to_class)
                            . '::' . ($method === strtolower($method) ? strtolower($to_method) : $to_method);
                    },
                    $content,
                );
            }

            if ($rename_file && $content === $from_file) {
                $content = $root_file_path;
            }

            $out .= 's:' . strlen($content) . ':"' . $content;
        }

        return $out;
    }

    private static function replay(Codebase $codebase, string $serialized): void
    {
        /** @var list<array{int, string, list<mixed>}> $log */
        $log = unserialize($serialized);

        foreach ($log as [$target, $method, $args]) {
            foreach ($args as $i => $arg) {
                if ($arg === self::CODEBASE_ARG) {
                    $args[$i] = $codebase;
                }
            }

            switch ($target) {
                case self::ISSUES:
                    IssueBuffer::add(...$args);
                    break;
                case self::CODE_USE:
                    $codebase->code_use_graph->{$method}(...$args);
                    break;
                case self::TAINT:
                    $codebase->taint_flow_graph?->{$method}(...$args);
                    break;
                case self::ANALYZER:
                    if ($method === 'addMixedCounts') {
                        [$file_path, $mixed, $non_mixed] = $args;
                        [$old_mixed, $old_non_mixed] = $codebase->analyzer->getMixedCountsForFile($file_path);
                        $codebase->analyzer->setMixedCountsForFile(
                            $file_path,
                            [$old_mixed + $mixed, $old_non_mixed + $non_mixed],
                        );
                    } else {
                        $codebase->analyzer->{$method}(...$args);
                    }
                    break;
                case self::FILE_REFERENCES:
                    $codebase->file_reference_provider->{$method}(...$args);
                    break;
                case self::METHODS:
                    $codebase->methods->{$method}(...$args);
                    break;
            }
        }
    }
}
