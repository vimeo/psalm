<?php

declare(strict_types=1);

namespace Psalm\Internal\Codebase;

use Psalm\Type\Atomic\TKeyedArray;
use Psalm\Type\Atomic\TLiteralString;
use Psalm\Type\Atomic\TString;
use Psalm\Type\TaintKind;
use Psalm\Type\Union;

use function array_any;
use function array_slice;
use function count;
use function in_array;
use function is_int;
use function preg_match;
use function preg_replace;
use function strtolower;

/**
 * The arguments of a command list that an interpreter may run: those after the option followed by the command or the
 * code (`bash -c`, `php -r`). The interpreter may be any element of the list, as another program may run it (`sudo
 * bash -c`, `docker exec app php -r`).
 *
 * @psalm-immutable
 * @internal
 */
final class InterpreterArguments
{
    /** The options followed by a shell command */
    private const SHELLS = [
        'ash' => self::COMMAND,
        'bash' => self::COMMAND,
        'cmd' => '~/[ckr]~i',
        'csh' => self::COMMAND,
        'dash' => self::COMMAND,
        'fish' => self::COMMAND,
        'ksh' => self::COMMAND,
        'mksh' => self::COMMAND,
        'pwsh' => '~^(--?|/)(c|e$|ec|en)~i',
        'runuser' => self::COMMAND,
        'sh' => self::COMMAND,
        'su' => self::COMMAND,
        'tcsh' => self::COMMAND,
        'zsh' => self::COMMAND,
    ];

    /** The options followed by code of another language, which escapeshellarg() doesn't escape */
    private const INTERPRETERS = [
        'bun' => self::NODE_CODE,
        'deno' => '/^eval$/',
        'elixir' => self::CODE,
        'groovy' => self::CODE,
        'julia' => self::CODE,
        'lua' => self::CODE,
        'luajit' => self::CODE,
        'node' => self::NODE_CODE,
        'nodejs' => self::NODE_CODE,
        'osascript' => self::CODE,
        'perl' => self::CODE,
        'php' => '/^-([a-zA-Z]*[rBRE]|-(run|process-(begin|code|end)))$/',
        'pypy' => self::PYTHON_CODE,
        'python' => self::PYTHON_CODE,
        'r' => self::CODE,
        'rscript' => self::CODE,
        'ruby' => self::CODE,
    ];

    // the one letter options may be joined (`-lc`, `-ne`)
    private const COMMAND = '/^-([a-zA-Z]*c[a-zA-Z]*|-.*command)$/i';
    // not the library of `ruby -rdate`
    private const CODE = '/^-([a-qs-zA-Z0-9]*[eE]|-(eval|print))$/';
    private const NODE_CODE = '/^-([a-zA-Z]*[ep]|-(eval|print))$/';
    private const PYTHON_CODE = '/^-[a-zA-Z]*c$/';

    /** The programs whose first argument isn't a script getting the next ones, even if it isn't an option */
    private const WITHOUT_SCRIPT = ['cmd', 'deno', 'pwsh', 'runuser', 'su'];

    /**
     * The offsets of the elements of the list an interpreter may run, unless they are literals, with the taints they
     * are sinks of
     *
     * @return array<int, int>
     * @psalm-pure
     */
    public static function getSinks(TKeyedArray $list): array
    {
        $sinks = [];
        // one more for the elements the list doesn't tell
        $count = count($list->properties) + ($list->fallback_params !== null ? 1 : 0);

        foreach ($list->properties as $offset => $element) {
            if (!is_int($offset)) {
                continue;
            }

            foreach (self::getProgramNames($element) as $name) {
                $first = self::getFirstRunOffset($list, $offset + 1, $name);
                if ($first === null) {
                    continue;
                }

                for ($run_offset = $first; $run_offset < $count; $run_offset++) {
                    if (!self::isLiteral($list, $run_offset)) {
                        $sinks[$run_offset] = ($sinks[$run_offset] ?? 0)
                            | (isset(self::INTERPRETERS[$name]) ? TaintKind::INPUT_EVAL : TaintKind::INPUT_SHELL);
                    }
                }
            }
        }

        return $sinks;
    }

    /**
     * Whether an interpreter may run one of the items, for a list whose type may not tell where they are: the option
     * may be anywhere after the interpreter, and a program that isn't known may be an interpreter too
     *
     * @param list<Union|null> $items null for unpacked items that aren't known
     * @psalm-pure
     */
    public static function mayRunItems(array $items): bool
    {
        foreach ($items as $offset => $item) {
            if ($item === null) {
                continue;
            }

            $next_item = $items[$offset + 1] ?? null;
            $names = self::getProgramNames($item);

            if ($offset === 0 && $names === [] && $next_item !== null) {
                foreach ([...self::SHELLS, ...self::INTERPRETERS] as $option) {
                    if (self::hasMatch($next_item, $option)) {
                        return true;
                    }
                }
            }

            foreach ($names as $name) {
                if ($name === 'ssh' || $name === 'powershell') {
                    return true;
                }

                $option = self::SHELLS[$name] ?? self::INTERPRETERS[$name] ?? null;

                if ($option === null) {
                    continue;
                }

                $takes_script = $may_be_script = !in_array($name, self::WITHOUT_SCRIPT, true);

                foreach (array_slice($items, $offset + 1) as $argument) {
                    if ($argument !== null && self::hasMatch($argument, $option)) {
                        return true;
                    }

                    // a script gets the next arguments; past an option, a literal may be the value of it
                    if ($may_be_script
                        && $argument !== null
                        && !$argument->possibly_undefined
                        && $argument->allStringLiterals()
                        && !self::hasMatch($argument, '/^[-+]/')
                    ) {
                        break;
                    }

                    $may_be_script = $takes_script && $argument === null;
                }
            }
        }

        return false;
    }

    /**
     * The offset of the first argument the program may run, $offset being that of its first argument; null if it runs
     * none
     *
     * @psalm-pure
     */
    private static function getFirstRunOffset(TKeyedArray $list, int $offset, string $name): ?int
    {
        // Windows PowerShell runs its arguments as a command without any option too
        if ($name === 'ssh' || $name === 'powershell') {
            return $offset;
        }

        $option = self::SHELLS[$name] ?? self::INTERPRETERS[$name] ?? null;
        if ($option === null
            || (!in_array($name, self::WITHOUT_SCRIPT, true)
                && self::isLiteral($list, $offset)
                && !self::mayMatch($list, $offset, '/^[-+]/'))
        ) {
            return null;
        }

        for ($i = $offset; isset($list->properties[$i]); $i++) {
            if (self::mayMatch($list, $i, $option)) {
                return $i + 1;
            }
        }

        return null;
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
     * @psalm-pure
     */
    private static function isLiteral(TKeyedArray $list, int $offset): bool
    {
        return isset($list->properties[$offset]) && $list->properties[$offset]->allStringLiterals();
    }

    /**
     * Whether one of the literals the element may be matches the pattern
     *
     * @param non-empty-string $pattern
     * @psalm-pure
     */
    private static function mayMatch(TKeyedArray $list, int $offset, string $pattern): bool
    {
        return isset($list->properties[$offset]) && self::hasMatch($list->properties[$offset], $pattern);
    }

    /**
     * @param non-empty-string $pattern
     * @psalm-pure
     */
    private static function hasMatch(Union $element, string $pattern): bool
    {
        return array_any(
            $element->getAtomicTypes(),
            static fn($atomic): bool => $atomic instanceof TLiteralString
                && preg_match($pattern, $atomic->value) === 1,
        );
    }
}
