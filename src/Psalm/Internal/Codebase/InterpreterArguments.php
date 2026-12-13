<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_any;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function preg_match;
use function preg_replace;
use function str_split;
use function str_starts_with;
use function strtolower;
use function substr;

/**
 * The arguments of a command list that an interpreter runs: the command of `bash -c`, the code of `php -r`. The
 * interpreter may be any element of the list, as another program may run it (`sudo bash -c`, `docker exec app php -r`).
 *
 * @internal
 */
final class InterpreterArguments
{
    /** They run the first operand if -c is among the options; the operands after it are its parameters ($0, $1) */
    private const SHELLS = ['ash', 'bash', 'csh', 'dash', 'fish', 'ksh', 'mksh', 'sh', 'tcsh', 'zsh'];

    /**
     * The options of the interpreters given code: those followed by code, those followed by something else, and those
     * followed by a script, whose arguments are all the next ones. The one letter options may be joined (`-ne`).
     */
    private const INTERPRETERS = [
        'bun' => [
            'code' => ['e', 'p', '--eval', '--print'],
            'value' => ['r', '--preload', '--require'],
            'script' => [],
        ],
        'deno' => ['code' => ['eval'], 'value' => [], 'script' => []],
        'elixir' => ['code' => ['e', '--eval'], 'value' => ['r'], 'script' => []],
        'groovy' => ['code' => ['e'], 'value' => [], 'script' => []],
        'julia' => ['code' => ['e', 'E', '--eval', '--print'], 'value' => ['L', 'p', 't'], 'script' => []],
        'lua' => ['code' => ['e'], 'value' => ['l'], 'script' => []],
        'luajit' => ['code' => ['e'], 'value' => ['l'], 'script' => []],
        'node' => self::NODE,
        'nodejs' => self::NODE,
        'osascript' => ['code' => ['e'], 'value' => ['l', 's'], 'script' => []],
        'perl' => ['code' => ['e', 'E'], 'value' => ['I', 'M', 'm'], 'script' => []],
        'php' => [
            'code' => ['r', 'B', 'R', 'E', '--run', '--process-begin', '--process-code', '--process-end'],
            'value' => ['c', 'd', 'z', '--define', '--php-ini', '--zend-extension'],
            'script' => ['f', 'F', '--file', '--process-file'],
        ],
        'pypy' => self::PYTHON,
        'python' => self::PYTHON,
        'r' => ['code' => ['e'], 'value' => [], 'script' => []],
        'rscript' => ['code' => ['e'], 'value' => [], 'script' => []],
        'ruby' => ['code' => ['e'], 'value' => ['C', 'E', 'I', 'r'], 'script' => []],
    ];

    private const NODE = [
        'code' => ['e', 'p', '--eval', '--print'],
        'value' => ['C', 'r', '--conditions', '--import', '--input-type', '--loader', '--require'],
        'script' => [],
    ];

    private const PYTHON = ['code' => ['c'], 'value' => ['W', 'X'], 'script' => ['m']];

    /** The parameters of PowerShell followed by the command, which may be shortened (`-c`) */
    private const POWERSHELL_COMMANDS = ['command', 'ec', 'encodedcommand'];

    /** The parameters of PowerShell followed by a value, which may be shortened too */
    private const POWERSHELL_VALUES = [
        'configurationname',
        'ep',
        'executionpolicy',
        'inputformat',
        'outputformat',
        'settingsfile',
        'version',
        'wd',
        'windowstyle',
        'workingdirectory',
    ];

    /**
     * The offsets of the elements of the list an interpreter runs, unless they are literals, with the taints they are
     * sinks of: the shell commands, or the code of other languages, which escapeshellarg() doesn't escape
     *
     * @return array<int, int>
     * @psalm-mutation-free
     */
    public static function getSinks(TKeyedArray $list): array
    {
        $sinks = [];
        for ($offset = 0, $count = count($list->properties); $offset < $count; $offset++) {
            foreach (self::getLiterals($list, $offset) as $literal) {
                $name = self::getProgramName($literal);

                if (in_array($name, self::SHELLS, true)) {
                    $offsets = self::getShellCommand($list, $offset + 1);
                    $taints = TaintKind::INPUT_SHELL;
                } elseif ($name === 'cmd' || $name === 'powershell' || $name === 'pwsh') {
                    $offsets = self::getWindowsShellCommand($list, $offset + 1, $name === 'cmd');
                    $taints = TaintKind::INPUT_SHELL;
                } elseif (isset(self::INTERPRETERS[$name])) {
                    $offsets = self::getCode($list, $offset + 1, self::INTERPRETERS[$name]);
                    $taints = TaintKind::INPUT_EVAL;
                } else {
                    continue;
                }

                foreach ($offsets as $code_offset) {
                    $sinks[$code_offset] = ($sinks[$code_offset] ?? 0) | $taints;
                }
            }
        }

        return $sinks;
    }

    /**
     * @return list<int>
     * @psalm-mutation-free
     */
    private static function getShellCommand(TKeyedArray $list, int $offset): array
    {
        $runs_command = false;

        while (($options = self::getLiterals($list, $offset)) !== []) {
            if (!array_any($options, static fn(string $option): bool => preg_match('/^[-+]/', $option) === 1)) {
                // a literal command or script
                return [];
            }

            $runs_command = $runs_command || array_any(
                $options,
                static fn(string $option): bool => preg_match('/^(-[a-zA-Z]*c[a-zA-Z]*|--command)$/', $option) === 1,
            );
            $has_value = array_any(
                $options,
                static fn(string $option): bool
                    => preg_match('/^([-+][a-zA-Z]*[oO]|--rcfile|--init-file)$/', $option) === 1,
            );
            $offset += $has_value ? 2 : 1;
        }

        return $runs_command && self::mayHave($list, $offset) ? [$offset] : [];
    }

    /**
     * cmd and PowerShell join all the arguments after the option into the command
     *
     * @return list<int>
     * @psalm-mutation-free
     */
    private static function getWindowsShellCommand(TKeyedArray $list, int $offset, bool $is_cmd): array
    {
        while (($options = self::getLiterals($list, $offset)) !== []) {
            $option = strtolower($options[0]);
            $offset++;

            if ($is_cmd ? preg_match('~^/[a-z]~', $option) !== 1 : preg_match('~^[-/][a-z]~', $option) !== 1) {
                return [];
            }

            $name = substr($option, 1);

            if ($is_cmd
                ? $name === 'c' || $name === 'k'
                : self::isPowerShellParameter($name, self::POWERSHELL_COMMANDS)
            ) {
                $offsets = [];
                for ($last = count($list->properties); $offset <= $last; $offset++) {
                    if (self::getLiterals($list, $offset) === [] && self::mayHave($list, $offset)) {
                        $offsets[] = $offset;
                    }
                }

                return $offsets;
            }

            if (!$is_cmd) {
                if (self::isPowerShellParameter($name, ['file'])) {
                    return [];
                }

                if (self::isPowerShellParameter($name, self::POWERSHELL_VALUES)) {
                    $offset++;
                }
            }
        }

        return [];
    }

    /**
     * @param list<string> $parameters
     * @psalm-pure
     */
    private static function isPowerShellParameter(string $name, array $parameters): bool
    {
        return array_any(
            $parameters,
            static fn(string $parameter): bool => str_starts_with($parameter, $name),
        );
    }

    /**
     * @param array{code: list<string>, value: list<string>, script: list<string>} $interpreter
     * @return list<int>
     * @psalm-mutation-free
     */
    private static function getCode(TKeyedArray $list, int $offset, array $interpreter): array
    {
        $offsets = [];

        while (($options = self::getLiterals($list, $offset)) !== []) {
            $offset++;
            $followed_by = array_map(
                static fn(string $option): ?string => self::getWhatFollows($option, $interpreter),
                $options,
            );

            if (in_array('code', $followed_by, true)) {
                if (self::getLiterals($list, $offset) === [] && self::mayHave($list, $offset)) {
                    $offsets[] = $offset;
                }
                $offset++;
            } elseif (in_array('value', $followed_by, true)) {
                $offset++;
            } elseif (!in_array('option', $followed_by, true)) {
                // a script: what follows are its arguments
                break;
            }
        }

        return $offsets;
    }

    /**
     * @param array{code: list<string>, value: list<string>, script: list<string>} $interpreter
     * @return 'code'|'value'|'option'|null null if the next elements are the arguments of a script
     * @psalm-pure
     */
    private static function getWhatFollows(string $option, array $interpreter): ?string
    {
        if (preg_match('/^-[^-]/', $option) !== 1) {
            return match (true) {
                in_array($option, $interpreter['code'], true) => 'code',
                in_array($option, $interpreter['value'], true) => 'value',
                in_array($option, $interpreter['script'], true), $option === '--' => null,
                default => str_starts_with($option, '-') ? 'option' : null,
            };
        }

        $letters = str_split(substr($option, 1));
        $last = count($letters) - 1;

        foreach ($letters as $i => $letter) {
            if (in_array($letter, $interpreter['script'], true)) {
                return null;
            }

            if (in_array($letter, $interpreter['value'], true)) {
                // the rest of the option is the value, if there is any
                return $i === $last ? 'value' : 'option';
            }

            if ($i === $last && in_array($letter, $interpreter['code'], true)) {
                return 'code';
            }
        }

        return 'option';
    }

    /**
     * The name of a program without its directory, its version and its extension: `php` of `/usr/bin/php8.4`
     *
     * @psalm-pure
     */
    private static function getProgramName(string $program): string
    {
        return (string) preg_replace('~^.*[/\\\\]|\.exe$|[-.]?\d+(\.\d+)*(\.exe)?$~', '', strtolower($program));
    }

    /**
     * Whether the list may have an element at the offset, one of those it doesn't tell included
     *
     * @psalm-pure
     */
    private static function mayHave(TKeyedArray $list, int $offset): bool
    {
        return isset($list->properties[$offset]) || $list->fallback_params !== null;
    }

    /**
     * @return list<string> empty if the element may not be a literal
     * @psalm-pure
     */
    private static function getLiterals(TKeyedArray $list, int $offset): array
    {
        $element = $list->properties[$offset] ?? null;

        return $element instanceof Union && $element->allStringLiterals()
            ? array_map(static fn($literal): string => $literal->value, array_values($element->getLiteralStrings()))
            : [];
    }
}
