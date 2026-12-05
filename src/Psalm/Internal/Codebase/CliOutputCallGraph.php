<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use Psalm\Codebase;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Internal\Provider\TaintAnalysisCacheProvider;
use Psalm\Type\Atomic\TNamedObject;

use function array_diff_key;
use function array_fill_keys;
use function array_keys;
use function array_pop;
use function array_values;
use function assert;
use function count;
use function explode;
use function is_array;
use function is_int;
use function ltrim;
use function str_contains;
use function strtolower;

/**
 * Finds private methods reachable exclusively from declared CLI entry points.
 *
 * @psalm-type Receiver = array{class: string, requires_final: bool, factories: list<lowercase-string>}
 * @psalm-type Call = array{caller: string|int, receiver: Receiver, method: lowercase-string, callable: bool}
 * @psalm-type Facts = array{
 *     calls: list<Call>,
 *     ambiguous: array<string, true>,
 *     classes_with_property_hooks: array<string, true>,
 * }
 * @internal
 */
final class CliOutputCallGraph
{
    /** @var array<string, true> */
    private array $cli = [];

    /** @var array<string, array<string, true>> */
    private array $edges = [];

    /** @var array<string, true> */
    private array $ambiguous = [];

    /** @var array<string, true> */
    private array $candidates = [];

    /** @var array<string, true> */
    private array $classes_with_property_hooks = [];

    /** @var array<string, true> */
    private array $final_classes = [];

    /** @var array<string, array<int, true>> */
    private array $cli_functions = [];

    private const UNKNOWN = '';
    private const CLI_FUNCTION = '#cli-function';

    private function __construct(private readonly Codebase $codebase)
    {
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $hashes
     * @return array<string, true>
     */
    public static function infer(
        Codebase $codebase,
        array $files,
        ?TaintAnalysisCacheProvider $cache = null,
        array $hashes = [],
    ): array {
        $graph = new self($codebase);
        $graph->collectMethods($files);
        $graph->collectFunctions($files);

        if ($graph->cli === [] || $graph->candidates === []) {
            return [];
        }

        foreach ($files as $file) {
            $hash = $hashes[$file] ?? null;
            $facts = $hash === null ? null : $cache?->getCliFacts($file, $hash);
            if ($facts === null) {
                $statements = $codebase->getStatementsForFile($file);
                if (isset($codebase->statements_provider->getErrors()[$file])) {
                    return [];
                }

                $facts = ['calls' => [], 'ambiguous' => [], 'classes_with_property_hooks' => []];
                foreach ($statements as $statement) {
                    self::scan($statement, self::UNKNOWN, self::UNKNOWN, $facts);
                    if (isset($facts['ambiguous']['*'])) {
                        break;
                    }
                }
                if ($hash !== null) {
                    $cache?->saveCliFacts($file, $hash, $facts);
                }
            }

            $graph->ambiguous += $facts['ambiguous'];
            $graph->classes_with_property_hooks += $facts['classes_with_property_hooks'];
            foreach ($facts['calls'] as $call) {
                $graph->recordCall($call, $graph->cli_functions[$file] ?? []);
            }
            if (isset($graph->ambiguous['*'])) {
                return [];
            }
        }

        return $graph->inferFromEdges();
    }

    /**
     * @param array<string, string> $files
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function collectMethods(array $files): void
    {
        foreach (ClassLikeStorageProvider::getAll() as $storage) {
            if ($storage->location === null || !isset($files[$storage->location->file_path])) {
                continue;
            }
            $class = strtolower($storage->name);
            if ($storage->final) {
                $this->final_classes[$class] = true;
            }
            $infer_private = CliOutput::canInferPrivateMethods($storage);
            foreach ($storage->methods as $name => $method) {
                $id = $class . '::' . $name;
                if (CliOutput::isCliMethod($this->codebase, $storage, $method)) {
                    $this->cli[$id] = true;
                } elseif ($infer_private && CliOutput::isPrivateMethodInferenceCandidate($method, $name)) {
                    $this->candidates[$id] = true;
                }
            }
        }
    }

    /**
     * @param array<string, string> $files
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function collectFunctions(array $files): void
    {
        foreach (FileStorageProvider::getAll() as $storage) {
            $file = $storage->file_path;
            if (!isset($files[$file])) {
                continue;
            }
            foreach ($storage->functions as $function) {
                if ($function->stmt_location !== null
                    && ($function->cli_only || CliOutput::requiresCliOnlyInstance($this->codebase, $function))
                ) {
                    $this->cli_functions[$file][$function->stmt_location->raw_file_start] = true;
                    $this->cli[self::CLI_FUNCTION] = true;
                }
            }
        }
    }

    /**
     * @return array<string, true>
     * @psalm-capabilities read-props
     */
    private function inferFromEdges(): array
    {
        $cli = self::reachable($this->cli, $this->edges);
        // Externally callable methods are absent from the inferred CLI set even when every recorded caller is CLI.
        $roots = array_fill_keys(array_keys(array_diff_key($this->edges, $cli)), true);
        foreach (array_diff_key($cli, [self::CLI_FUNCTION => true]) as $id => $_) {
            $parts = explode('::', $id, 2);
            assert(isset($parts[1]));
            [$class, $method] = $parts;
            if (isset($this->ambiguous[$id]) || isset($this->ambiguous[$class . '::*'])
                || isset($this->ambiguous['::' . $method])
                || isset($this->candidates[$id], $this->classes_with_property_hooks[$class])
            ) {
                $roots[$id] = true;
            }
        }

        return array_diff_key($cli, self::reachable($roots, $this->edges), $this->cli);
    }

    /**
     * @template T of string
     * @param array<T, true> $reached
     * @param array<T, array<T, true>> $edges
     * @return array<T, true>
     * @psalm-pure
     */
    public static function reachable(array $reached, array $edges): array
    {
        $pending = array_keys($reached);
        while ($pending !== []) {
            $source = array_pop($pending);
            foreach ($edges[$source] ?? [] as $target => $_) {
                if (!isset($reached[$target])) {
                    $reached[$target] = true;
                    $pending[] = $target;
                }
            }
        }
        return $reached;
    }

    /** @param Facts $facts */
    private static function scan(Node $node, string $class, string|int $caller, array &$facts): void
    {
        if ($node instanceof ClassLike) {
            $class = strtolower((string) $node->getAttribute('namespacedName'));
            $caller = self::UNKNOWN;
        } elseif ($node instanceof ClassMethod && $class !== self::UNKNOWN) {
            $caller = $class . '::' . $node->name->toLowerString();
        } elseif ($node instanceof Function_) {
            $caller = $node->getStartFilePos();
        } elseif ($node instanceof FunctionLike) {
            // Property access can run hooks independently of the recorded method calls.
            if ($node instanceof PropertyHook && $class !== self::UNKNOWN) {
                $facts['classes_with_property_hooks'][$class] = true;
            }
            $caller = self::UNKNOWN;
        } elseif ($node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall) {
            $facts['calls'][] = [
                'caller' => $caller,
                'receiver' => self::describeReceiver($node instanceof StaticCall ? $node->class : $node->var, $class),
                'method' => match (true) {
                    $node->name instanceof Identifier => $node->name->toLowerString(),
                    $node->name instanceof String_ => strtolower($node->name->value),
                    default => '*',
                },
                'callable' => $node->isFirstClassCallable(),
            ];
        } elseif ($node instanceof String_ && str_contains($node->value, '::')) {
            // A string callable might escape the scope that creates it.
            $parts = explode('::', strtolower(ltrim($node->value, '\\')), 2);
            assert(isset($parts[1]));
            [$target, $method] = $parts;
            $target = match ($target) {
                'self', 'static' => $class,
                'parent' => self::UNKNOWN,
                default => $target,
            };
            $facts['ambiguous'][$target . '::' . ($method === '' ? '*' : $method)] = true;
        } elseif ($node instanceof Array_ && count($node->items) === 2) {
            foreach ($node->items as $item) {
                if ($item->value instanceof String_) {
                    $facts['ambiguous']['::' . strtolower($item->value->value)] = true;
                }
            }
            // A dynamically named callable can bind a private method from its declaring scope.
            $items = array_values($node->items);
            assert(isset($items[1]));
            $receiver = $items[0]->value;
            if ($class !== self::UNKNOWN && !$items[1]->value instanceof String_
                && ($receiver instanceof Variable || $receiver instanceof ClassConstFetch)
            ) {
                $facts['ambiguous'][$class . '::*'] = true;
            }
        } elseif ($node instanceof Eval_) {
            $facts['ambiguous']['*'] = true;
        } elseif ($class !== self::UNKNOWN && ($node instanceof Include_
                || ($node instanceof FuncCall && !$node->name instanceof Name))
        ) {
            // A dynamic callable or included file can dispatch to private methods in this scope.
            $facts['ambiguous'][$class . '::*'] = true;
        }

        foreach ($node->getSubNodeNames() as $name) {
            /** @psalm-suppress MixedAssignment PhpParser exposes its children by name. */
            $child = $node->$name;
            if ($child instanceof Node) {
                self::scan($child, $class, $caller, $facts);
            } elseif (is_array($child)) {
                /** @psalm-suppress MixedAssignment PhpParser uses heterogeneous lists of children. */
                foreach ($child as $element) {
                    if ($element instanceof Node) {
                        self::scan($element, $class, $caller, $facts);
                    }
                }
            }
        }
    }

    /**
     * @param Call $call
     * @param array<int, true> $cli_functions
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function recordCall(array $call, array $cli_functions): void
    {
        $receiver = $call['receiver'];
        $target = $receiver['class'];
        if ($receiver['requires_final'] && !isset($this->final_classes[$target])) {
            $target = self::UNKNOWN;
        }
        foreach ($receiver['factories'] as $factory) {
            $target = $this->factoryResultClass($target, $factory);
        }

        $method = $call['method'];
        if ($target === self::UNKNOWN && $method === '*') {
            $this->ambiguous['*'] = true;
            return;
        }
        $id = $target . '::' . $method;
        if ($target === self::UNKNOWN || $method === '*' || $call['callable']) {
            $this->ambiguous[$id] = true;
        } elseif (isset($this->candidates[$id]) || isset($this->cli[$id])) {
            $caller = $call['caller'];
            if (is_int($caller)) {
                $caller = isset($cli_functions[$caller]) ? self::CLI_FUNCTION : self::UNKNOWN;
            }
            $this->edges[$caller][$id] = true;
        }
    }

    /** @return Receiver */
    private static function describeReceiver(Expr|Name $receiver, string $class): array
    {
        if ($receiver instanceof New_) {
            $receiver = $receiver->class;
        }
        if ($receiver instanceof StaticCall && $receiver->name instanceof Identifier
            && !$receiver->isFirstClassCallable()
        ) {
            $result = self::describeReceiver($receiver->class, $class);
            $result['factories'][] = $receiver->name->toLowerString();
            return $result;
        }

        $target = self::UNKNOWN;
        $requires_final = false;
        if ($receiver instanceof Name) {
            $name = $receiver->toLowerString();
            $requires_final = $name === 'static';
            $target = match ($name) {
                'self', 'static' => $class,
                'parent' => self::UNKNOWN,
                default => strtolower((string) $receiver->getAttribute('resolvedName')),
            };
        } elseif ($receiver instanceof Variable && $receiver->name === 'this') {
            $target = $class;
            $requires_final = true;
        }

        return ['class' => $target, 'requires_final' => $requires_final, 'factories' => []];
    }

    /**
     * @param lowercase-string $name
     * @psalm-capabilities read-props
     */
    private function factoryResultClass(string $target, string $name): string
    {
        if (!isset($this->final_classes[$target])) {
            return self::UNKNOWN;
        }
        $method = $this->codebase->methods->getDeclaringMethodId(
            new MethodIdentifier($target, $name),
        );
        if ($method === null) {
            return self::UNKNOWN;
        }
        $storage = $this->codebase->methods->getStorage($method);
        $type = $storage->signature_return_type;
        if (!$storage->is_static || $type === null || !$type->isSingleAtomic()) {
            return self::UNKNOWN;
        }
        $object = $type->getSingleAtomic();
        if (!$object instanceof TNamedObject || $object->extra_types) {
            return self::UNKNOWN;
        }
        $result = $object->is_static || strtolower($object->value) === 'static' ? $target : strtolower($object->value);
        return isset($this->final_classes[$result]) ? $result : self::UNKNOWN;
    }
}
