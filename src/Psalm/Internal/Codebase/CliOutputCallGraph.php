<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use Psalm\Codebase;
use Psalm\Internal\MethodIdentifier;
use Psalm\Internal\Provider\ClassLikeStorageProvider;
use Psalm\Internal\Provider\FileStorageProvider;
use Psalm\Type\Atomic\TNamedObject;

use function array_diff_key;
use function array_fill_keys;
use function array_keys;
use function array_pop;
use function assert;
use function count;
use function explode;
use function is_array;
use function ltrim;
use function str_contains;
use function str_starts_with;
use function strtolower;

/**
 * Finds methods reachable from declared CLI methods and from no other project entry point.
 *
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
     * @return array<string, true>
     */
    public static function infer(Codebase $codebase, array $files): array
    {
        $graph = new self($codebase);
        $graph->collectMethods($files);
        $graph->collectFunctions($files);

        if ($graph->cli === [] || $graph->candidates === []) {
            return [];
        }

        foreach ($files as $file) {
            $statements = $codebase->getStatementsForFile($file);
            if (isset($codebase->statements_provider->getErrors()[$file])) {
                return [];
            }
            foreach ($statements as $statement) {
                $graph->scan($statement, self::UNKNOWN, self::UNKNOWN, $graph->cli_functions[$file] ?? []);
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
            foreach ($storage->methods as $name => $method) {
                $id = $class . '::' . $name;
                if (CliOutput::isCliMethod($this->codebase, $storage, $method)) {
                    $this->cli[$id] = true;
                } elseif ($storage->final && !$storage->used_traits && !$storage->public_api
                    && !$method->public_api && !str_starts_with($name, '__')
                ) {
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
        $roots = array_fill_keys(array_keys(array_diff_key($this->edges, $cli)), true);
        foreach (array_diff_key($cli, $this->cli) as $id => $_) {
            $parts = explode('::', $id, 2);
            assert(isset($parts[1]));
            [$class, $method] = $parts;
            if (isset($this->ambiguous[$id]) || isset($this->ambiguous[$class . '::*'])
                || isset($this->ambiguous['::' . $method])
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

    /** @param array<int, true> $cli_functions */
    private function scan(Node $node, string $class, string $caller, array $cli_functions): void
    {
        if ($node instanceof ClassLike) {
            $class = strtolower((string) $node->getAttribute('namespacedName'));
            $caller = self::UNKNOWN;
        } elseif ($node instanceof ClassMethod && $class !== self::UNKNOWN) {
            $caller = $class . '::' . $node->name->toLowerString();
        } elseif ($node instanceof Function_ && isset($cli_functions[$node->getStartFilePos()])) {
            $caller = self::CLI_FUNCTION;
        } elseif ($node instanceof FunctionLike) {
            // The declaration does not establish where a callable is invoked.
            $caller = self::UNKNOWN;
        } elseif ($node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall) {
            $this->recordCall($node, $class, $caller);
        } elseif ($node instanceof String_ && str_contains($node->value, '::')) {
            // A string callable might escape the scope that creates it.
            $this->ambiguous[strtolower(ltrim($node->value, '\\'))] = true;
        } elseif ($node instanceof Array_ && count($node->items) === 2) {
            foreach ($node->items as $item) {
                if ($item->value instanceof String_) {
                    $this->ambiguous['::' . strtolower($item->value->value)] = true;
                }
            }
        } elseif ($node instanceof Eval_) {
            $this->ambiguous['*'] = true;
        }

        foreach ($node->getSubNodeNames() as $name) {
            /** @psalm-suppress MixedAssignment PhpParser exposes its children by name. */
            $child = $node->$name;
            if ($child instanceof Node) {
                $this->scan($child, $class, $caller, $cli_functions);
            } elseif (is_array($child)) {
                /** @psalm-suppress MixedAssignment PhpParser uses heterogeneous lists of children. */
                foreach ($child as $element) {
                    if ($element instanceof Node) {
                        $this->scan($element, $class, $caller, $cli_functions);
                    }
                }
            }
        }
    }

    private function recordCall(MethodCall|NullsafeMethodCall|StaticCall $call, string $class, string $caller): void
    {
        $target = $this->receiverClass($call instanceof StaticCall ? $call->class : $call->var, $class);
        $method = match (true) {
            $call->name instanceof Identifier => $call->name->toLowerString(),
            $call->name instanceof String_ => strtolower($call->name->value),
            default => '*',
        };
        if ($target === self::UNKNOWN && $method === '*') {
            $this->ambiguous['*'] = true;
            return;
        }
        $id = $target . '::' . $method;
        if ($target === self::UNKNOWN || $method === '*' || $call->isFirstClassCallable()) {
            $this->ambiguous[$id] = true;
        } elseif (isset($this->candidates[$id])) {
            $this->edges[$caller][$id] = true;
        }
    }

    private function receiverClass(Expr|Name $receiver, string $class): string
    {
        if ($receiver instanceof New_) {
            $receiver = $receiver->class;
        }
        $final_scope = isset($this->final_classes[$class]);
        return match (true) {
            $receiver instanceof StaticCall => $this->factoryResultClass($receiver, $class),
            $receiver instanceof Name => match ($receiver->toLowerString()) {
                'self' => $class,
                'static' => $final_scope ? $class : self::UNKNOWN,
                'parent' => self::UNKNOWN,
                default => strtolower((string) $receiver->getAttribute('resolvedName')),
            },
            $receiver instanceof Variable && $receiver->name === 'this' && $final_scope => $class,
            default => self::UNKNOWN,
        };
    }

    private function factoryResultClass(StaticCall $call, string $class): string
    {
        if (!$call->name instanceof Identifier || $call->isFirstClassCallable()) {
            return self::UNKNOWN;
        }
        $target = $this->receiverClass($call->class, $class);
        if (!isset($this->final_classes[$target])) {
            return self::UNKNOWN;
        }
        $method = $this->codebase->methods->getDeclaringMethodId(
            new MethodIdentifier($target, $call->name->toLowerString()),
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
