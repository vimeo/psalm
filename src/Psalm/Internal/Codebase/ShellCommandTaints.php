<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\CodeLocation;
use Psalm\Internal\DataFlow\DataFlowNode;
use Psalm\Storage\FunctionLikeParameter;
use Psalm\Type\Atomic;
use Psalm\Type\Atomic\TArray;
use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_any;
use function array_key_first;
use function array_keys;
use function count;
use function strlen;
use function strtolower;
use function substr;

/**
 * The command of proc_open() and Amp\Process\Process::start(): a string is run by the shell, so it is a shell sink
 * whole. A list is run without it, each element an argument the program gets as it is, so only the program, the first
 * element, and what an interpreter runs (see InterpreterArguments) are sinks: the program of a list is under 0, that
 * of an array of a single known key under it; the first of any other array may be under any key (a shape doesn't tell
 * the order of its keys), so all its values are sinks.
 *
 * @internal
 */
final class ShellCommandTaints
{
    /** The function-likes running a command, by lowercase id, with the name of the parameter of the command */
    private const COMMANDS = [
        'proc_open' => 'command',
        'amp\process\process::start' => 'command',
    ];

    /**
     * @psalm-pure
     */
    public static function runsCommand(string $function_id): bool
    {
        return isset(self::COMMANDS[strtolower($function_id)]);
    }

    /**
     * Makes the command a call of a function-like of COMMANDS is given a shell sink, from the node of the argument
     *
     * @param bool $unpacked whether the argument is unpacked: which elements are the program isn't known
     */
    public static function addArgumentSink(
        TaintFlowGraph $graph,
        string $cased_function_id,
        FunctionLikeParameter $param,
        Union $input_type,
        DataFlowNode $argument_node,
        CodeLocation $arg_location,
        bool $unpacked,
    ): void {
        if ((self::COMMANDS[strtolower($cased_function_id)] ?? null) !== $param->name) {
            return;
        }

        $paths = $unpacked ? ['arg' => TaintKind::INPUT_SHELL] : [];
        foreach ($unpacked ? [] : $input_type->getAtomicTypes() as $atomic) {
            foreach (self::getPaths($atomic) as $path => $taints) {
                $paths[$path] = ($paths[$path] ?? 0) | $taints;
            }
        }

        // the type of a command built apart from the call may not tell its arguments
        $may_run_unknown_code = array_keys($paths) === ["arrayvalue-fetch-'0'"] && array_any(
            $input_type->getAtomicTypes(),
            static fn(Atomic $atomic): bool => $atomic instanceof TKeyedArray
                && !(isset($atomic->properties[1]) && $atomic->properties[1]->allStringLiterals()),
        );

        // the flows into the whole command, or into any value of it, are also those into each of its elements
        $covering_path = isset($paths['arg']) ? 'arg' : 'arrayvalue-fetch';
        $covered_taints = $paths[$covering_path] ?? 0;

        foreach ([
            TaintKind::INPUT_SHELL => 'shell command of ',
            TaintKind::INPUT_EVAL => 'code run by the command of ',
        ] as $taint => $label) {
            foreach ($paths as $path => $taints) {
                if (($taints & $taint) === 0
                    || ($path !== $covering_path && ($covered_taints & $taint) !== 0)
                ) {
                    continue;
                }

                // a sink for each path: two nodes have only one path between them
                $element = match ($path) {
                    'arg' => '',
                    'arrayvalue-fetch' => '[*]',
                    default => '[' . substr($path, strlen('arrayvalue-fetch-')) . ']',
                };
                $sink = DataFlowNode::getForAssignment($label . $cased_function_id . $element, $arg_location)
                    ->setTaints($taint);
                $graph->addSink($sink);
                $graph->addCommandSink($sink, $may_run_unknown_code);
                $graph->addPath($argument_node, $sink, $path);
            }
        }
    }

    /**
     * The paths the parts of a command of type $atomic that are run take to the sinks, with the taints of these; none
     * for those the type tells are literals
     *
     * @return array<string, int>
     * @psalm-mutation-free
     */
    private static function getPaths(Atomic $atomic): array
    {
        if ($atomic instanceof TKeyedArray) {
            // the program of a list is under 0; a shape doesn't tell the order of its keys, unless it has only one
            if ($atomic->is_list) {
                $program = $atomic->properties[0] ?? null;
                $paths = [];

                foreach (InterpreterArguments::getSinks($atomic) as $offset => $taints) {
                    $paths["arrayvalue-fetch-'" . $offset . "'"] = $taints;
                }

                // what the flows don't tell apart, the type may: a program pushed first isn't under a known key
                if ($program === null || $program->possibly_undefined || !$program->allStringLiterals()) {
                    $paths["arrayvalue-fetch-'0'"] = TaintKind::INPUT_SHELL;
                }

                return $paths;
            }

            if ($atomic->isSealed() && count($atomic->properties) === 1) {
                return ["arrayvalue-fetch-'" . array_key_first($atomic->properties) . "'" => TaintKind::INPUT_SHELL];
            }

            return ['arrayvalue-fetch' => TaintKind::INPUT_SHELL];
        }

        if ($atomic instanceof TArray) {
            return ['arrayvalue-fetch' => TaintKind::INPUT_SHELL];
        }

        // a string, or what isn't known to be an array
        return ['arg' => TaintKind::INPUT_SHELL];
    }
}
