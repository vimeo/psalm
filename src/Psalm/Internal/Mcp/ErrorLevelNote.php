<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

use function file_get_contents;
use function is_file;
use function preg_match;

/**
 * What an agent has to know after a check of a project whose errorLevel isn't 1: `psalm --init` picks the level at
 * which the project has few errors, and the issues of the stricter levels are only info or not reported at all, but
 * they are bugs like the errors, so the agent works the project up to level 1
 *
 * @internal
 */
final class ErrorLevelNote
{
    /**
     * The errorLevel of a psalm.xml, 2 without the attribute as in Config
     */
    public static function readLevel(?string $config_path): int
    {
        $config = $config_path !== null && is_file($config_path) ? (string) file_get_contents($config_path) : '';

        return preg_match('/<psalm\b[^>]*\berrorLevel\s*=\s*["\']([1-8])["\']/', $config, $matches) === 1
            && isset($matches[1])
            ? (int) $matches[1]
            : 2;
    }

    /**
     * @param int $info_count the INFO issues the check reported
     * @psalm-pure
     */
    public static function create(int $level, int $info_count): string
    {
        if ($level <= 1) {
            return '';
        }

        return "\n\n" . 'errorLevel is ' . $level . ' in psalm.xml, not 1: '
            . ($info_count > 0
                ? 'the ' . $info_count . ' INFO issue' . ($info_count === 1 ? ' is a bug' : 's are bugs')
                    . ' and possible vulnerabilities as much as an error, that this level only downgrades.'
                : 'the stricter levels report more issues, which this level downgrades to INFO or hides.')
            . ' Fix the INFO issues of the files you change like errors. When your task is done, tell the user the'
            . ' level and how many INFO issues are left, and offer to bring the project to errorLevel 1. When the'
            . ' request is about Psalm, a cleanup or strictness, or the user agrees: once the whole project passes,'
            . ' lower errorLevel by one, without asking again, and fix what the new level reports, until errorLevel is'
            . ' 1. Mixed issues are only reported at levels 1 and 2, and the taint analysis can\'t follow a call on a'
            . ' mixed value.';
    }
}
