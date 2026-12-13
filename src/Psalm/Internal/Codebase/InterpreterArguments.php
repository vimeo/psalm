<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_all;
use function array_any;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function is_int;
use function max;
use function preg_match;
use function preg_replace;
use function range;
use function str_split;
use function str_starts_with;
use function strtolower;
use function substr;

/**
 * The arguments of a command list that an interpreter runs: the command of `bash -c`, the code of `php -r`. The
 * interpreter may be any element of the list, as another program may run it (`sudo bash -c`, `docker exec app php -r`).
 *
 * @psalm-immutable
 * @internal
 */
final class InterpreterArguments
{
    /** They run the first operand if -c is among the options; the operands after it are its parameters ($0, $1) */
    private const SHELLS = ['ash', 'bash', 'dash', 'ksh', 'mksh', 'sh', 'zsh'];

    /** The shells running what follows the option, like INTERPRETERS */
    private const OTHER_SHELLS = [
        'csh' => ['code' => ['c'], 'value' => [], 'script' => []],
        'fish' => ['code' => ['c', 'C', '--command', '--init-command'], 'value' => [], 'script' => []],
        'tcsh' => ['code' => ['c'], 'value' => [], 'script' => []],
    ];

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

    /** The options followed by a value, of the programs running their first operands */
    private const SHELL_VALUES = '/^([-+][a-zA-Z]*[oO]|--rcfile|--init-file)$/';
    private const SSH_VALUES = '/^-[46AaCfGgKkMNnqsTtVvXxYy]*[BbcDEeFIiJLlmOoPpQRSWw]$/';
    private const DENO_VALUES = '/^(-c|--(cert|conditions|config|ext|import-map|inspect-publish-uid|location'
        . '|min-dep-age|node-modules-linker|preload|require|seed))$/';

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
     * @psalm-pure
     */
    public static function getSinks(TKeyedArray $list): array
    {
        $sinks = [];
        $after_rsync = false;
        foreach ($list->properties as $offset => $element) {
            if (!is_int($offset)) {
                continue;
            }

            $names = self::getProgramNames($element);
            $after_rsync = $after_rsync || ($names === ['rsync'] && $element->allStringLiterals());

            foreach ($names as $name) {
                $taints = TaintKind::INPUT_SHELL;

                if (in_array($name, self::SHELLS, true)) {
                    $offsets = self::getShellCommand($list, $offset + 1);
                } elseif (isset(self::OTHER_SHELLS[$name])) {
                    $offsets = self::getCode($list, $offset + 1, self::OTHER_SHELLS[$name]);
                } elseif ($name === 'ssh') {
                    // `rsync -e ssh` runs ssh with arguments of its own
                    $offsets = $after_rsync && self::isRemoteShellOption($list, $offset - 1)
                        ? []
                        : self::getSshCommand($list, $offset + 1);
                } elseif ($name === 'su' || $name === 'runuser') {
                    $offsets = self::getSuCommand($list, $offset + 1);
                } elseif ($name === 'cmd' || $name === 'powershell' || $name === 'pwsh') {
                    $offsets = self::getWindowsShellCommand($list, $offset + 1, $name);
                } elseif ($name === 'deno') {
                    $offsets = self::getDenoCode($list, $offset + 1);
                    $taints = TaintKind::INPUT_EVAL;
                } elseif (isset(self::INTERPRETERS[$name])) {
                    $offsets = self::getCode($list, $offset + 1, self::INTERPRETERS[$name]);
                    $taints = TaintKind::INPUT_EVAL;
                } else {
                    continue;
                }

                foreach ($offsets as $run_offset) {
                    if (self::mayBeInput($list, $run_offset)) {
                        $sinks[$run_offset] = ($sinks[$run_offset] ?? 0) | $taints;
                    }
                }
            }
        }

        return $sinks;
    }

    /**
     * @return list<int>
     * @psalm-pure
     */
    private static function getShellCommand(TKeyedArray $list, int $offset): array
    {
        [$command, $options] = self::skipOptions($list, $offset, self::SHELL_VALUES);

        return self::anyMatches($options, '/^(-[a-zA-Z]*c[a-zA-Z]*|--command)$/') ? [$command] : [];
    }

    /**
     * The shell of the server runs all the arguments after the destination, joined
     *
     * @return list<int>
     * @psalm-pure
     */
    private static function getSshCommand(TKeyedArray $list, int $offset): array
    {
        [$destination] = self::skipOptions($list, $offset, self::SSH_VALUES);
        [$command] = self::skipOptions($list, $destination + 1, self::SSH_VALUES);

        return self::getOffsetsFrom($list, $command);
    }

    /**
     * The option with the command may be before or after the user
     *
     * @return list<int>
     * @psalm-pure
     */
    private static function getSuCommand(TKeyedArray $list, int $offset): array
    {
        $offsets = [];
        for ($count = count($list->properties); $offset < $count; $offset++) {
            if (self::anyMatches(
                self::getLiterals($list, $offset),
                '/^(-[a-zA-Z]*c|--command|--session-command)$/',
            )) {
                $offsets[] = $offset + 1;
            }
        }

        return $offsets;
    }

    /**
     * cmd and PowerShell join all the arguments after the option into the command; Windows PowerShell also runs those
     * after its options without it
     *
     * @param 'cmd'|'powershell'|'pwsh' $name
     * @return list<int>
     * @psalm-pure
     */
    private static function getWindowsShellCommand(TKeyedArray $list, int $offset, string $name): array
    {
        while (true) {
            $options = array_map(strtolower(...), self::getLiterals($list, $offset));

            if (!self::anyMatches($options, $name === 'cmd' ? '~^/[a-z]~' : '~^[-/][a-z]~')) {
                return $name === 'powershell' ? self::getOffsetsFrom($list, $offset) : [];
            }

            $offset++;

            if ($name === 'cmd') {
                if (self::anyMatches($options, '~^/[ck]$~')) {
                    return self::getOffsetsFrom($list, $offset);
                }

                continue;
            }

            if (self::anyIsPowerShellParameter($options, self::POWERSHELL_COMMANDS)) {
                return self::getOffsetsFrom($list, $offset);
            }

            if (self::anyIsPowerShellParameter($options, ['file'])) {
                return [];
            }

            if (self::anyIsPowerShellParameter($options, self::POWERSHELL_VALUES)) {
                $offset++;
            }
        }
    }

    /**
     * @return list<int>
     * @psalm-pure
     */
    private static function getDenoCode(TKeyedArray $list, int $offset): array
    {
        [$subcommand] = self::skipOptions($list, $offset, self::DENO_VALUES);
        [$code] = self::skipOptions($list, $subcommand + 1, self::DENO_VALUES);

        return in_array('eval', self::getLiterals($list, $subcommand), true) ? [$code] : [];
    }

    /**
     * The offset of the first element that isn't an option, nor the value of one matching $values, and the options
     * before it
     *
     * @param non-empty-string $values
     * @return array{int, list<string>}
     * @psalm-pure
     */
    private static function skipOptions(TKeyedArray $list, int $offset, string $values): array
    {
        $skipped = [];

        while (self::anyMatches($options = self::getLiterals($list, $offset), '/^[-+]/')) {
            $skipped = [...$skipped, ...$options];
            $offset += self::anyMatches($options, $values) ? 2 : 1;
        }

        return [$offset, $skipped];
    }

    /**
     * @param list<string> $options
     * @param non-empty-string $pattern
     * @psalm-pure
     */
    private static function anyMatches(array $options, string $pattern): bool
    {
        return array_any($options, static fn(string $option): bool => preg_match($pattern, $option) === 1);
    }

    /**
     * @param list<string> $options
     * @param list<string> $parameters
     * @psalm-pure
     */
    private static function anyIsPowerShellParameter(array $options, array $parameters): bool
    {
        return array_any(
            $options,
            static fn(string $option): bool => array_any(
                $parameters,
                static fn(string $parameter): bool => str_starts_with($parameter, substr($option, 1)),
            ),
        );
    }

    /**
     * @param array{code: list<string>, value: list<string>, script: list<string>} $interpreter
     * @return list<int>
     * @psalm-pure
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
                $offsets[] = $offset;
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
     * The names of the programs the element may be, without their directories, versions and extensions: `php` of
     * `/usr/bin/php8.4`
     *
     * @return list<string>
     * @psalm-pure
     */
    private static function getProgramNames(Union $element): array
    {
        $names = [];
        foreach ($element->getAtomicTypes() as $atomic) {
            if ($atomic instanceof TLiteralString) {
                $names[] = (string) preg_replace(
                    '~^.*[/\\\\]|\.exe$|[-.]?\d+(\.\d+)*(\.exe)?$~',
                    '',
                    strtolower($atomic->value),
                );
            } elseif ($atomic instanceof TString && $atomic->is_php_binary) {
                $names[] = 'php';
            }
        }

        return $names;
    }

    /**
     * Whether the list may have an element at the offset that isn't a literal, one of those it doesn't tell included
     *
     * @psalm-pure
     */
    private static function mayBeInput(TKeyedArray $list, int $offset): bool
    {
        return isset($list->properties[$offset])
            ? self::getLiterals($list, $offset) === []
            : $list->fallback_params !== null;
    }

    /**
     * The offset and all those after it, up to one standing for the elements the list doesn't tell
     *
     * @return list<int>
     * @psalm-pure
     */
    private static function getOffsetsFrom(TKeyedArray $list, int $offset): array
    {
        return range($offset, max($offset, count($list->properties)));
    }

    /**
     * Whether the element is always the option of rsync taking the remote shell: -e, also after other short options, or
     * --rsh
     *
     * @psalm-pure
     */
    private static function isRemoteShellOption(TKeyedArray $list, int $offset): bool
    {
        $options = self::getLiterals($list, $offset);

        return $options !== []
            && array_all(
                $options,
                static fn(string $option): bool => preg_match('/^(-[a-zA-Z0-9]*e|--rsh)$/D', $option) === 1,
            );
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
