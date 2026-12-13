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

use function array_key_first;
use function count;
use function strtolower;

/**
 * The command of proc_open() and Amp\Process\Process::start(): a string is run by the shell, so it is a shell sink
 * whole. A list is run without it, each element an argument the program gets as it is, so only the program, the first
 * element, is a sink: that of a list is under 0, that of an array of a single known key under it; the first of any
 * other array may be under any key (a shape doesn't tell the order of its keys), so all its values are sinks.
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

        $sink = DataFlowNode::getForAssignment('shell command of ' . $cased_function_id, $arg_location)
            ->setTaints(TaintKind::INPUT_SHELL);
        $graph->addSink($sink);

        $paths = [];
        foreach ($unpacked ? [] : $input_type->getAtomicTypes() as $atomic) {
            $path = self::getPath($atomic);
            if ($path !== null) {
                $paths[$path] = true;
            }
        }

        if ($unpacked) {
            $paths['arg'] = true;
        }

        foreach ($paths as $path => $_) {
            $graph->addPath($argument_node, $sink, $path);
        }
    }

    /**
     * The path the part of a command of type $atomic that the shell or the program runs takes to the sink; null if the
     * type tells it is a literal
     *
     * @psalm-mutation-free
     */
    private static function getPath(Atomic $atomic): ?string
    {
        if ($atomic instanceof TKeyedArray) {
            // the program of a list is under 0; a shape doesn't tell the order of its keys, unless it has only one
            if ($atomic->is_list) {
                $program = $atomic->properties[0] ?? null;

                // what the flows don't tell apart, the type may: a program pushed first isn't under a known key
                if ($program !== null && !$program->possibly_undefined && $program->allStringLiterals()) {
                    return null;
                }

                return "arrayvalue-fetch-'0'";
            }

            if ($atomic->isSealed() && count($atomic->properties) === 1) {
                return "arrayvalue-fetch-'" . array_key_first($atomic->properties) . "'";
            }

            return 'arrayvalue-fetch';
        }

        if ($atomic instanceof TArray) {
            return 'arrayvalue-fetch';
        }

        // a string, or what isn't known to be an array
        return 'arg';
    }
}
