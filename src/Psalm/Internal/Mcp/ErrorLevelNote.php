<?php

declare(strict_types=1);

namespace Psalm\Internal\Mcp;

/**
 * What an agent has to know after a check of a project whose errorLevel isn't 1: `psalm --init` picks the level at
 * which the project has few errors, and the issues of the stricter levels are only info or not reported at all, but
 * they are bugs like the errors, so the agent works the project up to level 1
 *
 * @internal
 * @psalm-pure
 */
final class ErrorLevelNote
{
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
                    . ' that this level only downgrades.'
                : 'the stricter levels report more issues, which this level downgrades to INFO or hides.')
            . ' Fix those of the files you change like errors. When your task is done, tell the user the level and the'
            . ' INFO count, and offer to bring the project to errorLevel 1. If the user agrees, or the request is about'
            . ' a cleanup, strictness or Psalm itself, not a narrow task: lower errorLevel by one each time the whole'
            . ' project passes, without asking again, until errorLevel is 1.';
    }
}
