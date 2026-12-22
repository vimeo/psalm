<?php

declare(strict_types=1);

namespace Psalm\Internal\Cli;

use function fopen;
use function ini_get;

use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;
use const STDERR;
use const STDOUT;

/**
 * What the processes of overlay mode have in common with those they start. Loaded before the autoloaders: plain PHP.
 *
 * @internal
 */
final class OverlayProcess
{
    /** @var resource|null */
    private static mixed $answers = null;

    /**
     * The descriptor on which a process answers the one that started it. Code of the project can print to STDOUT, but
     * Windows passes no other descriptor on.
     *
     * @psalm-pure
     */
    public static function getAnswersDescriptor(): int
    {
        return DIRECTORY_SEPARATOR === '/' ? 3 : 1;
    }

    /**
     * PHP as it runs here. The caches are keyed on the functions it has.
     *
     * @return non-empty-list<string>
     * @psalm-capabilities read-globals
     */
    public static function getPhpCommand(): array
    {
        return [PHP_BINARY, '-d', 'disable_functions=' . (string) ini_get('disable_functions')];
    }

    /**
     * For proc_open()
     *
     * @psalm-pure
     * @param resource|list{'pipe', 'r'} $stdin
     * @return array<int, resource|list{'pipe', 'r'|'w'}>
     */
    public static function getDescriptors(mixed $stdin): array
    {
        return [self::getAnswersDescriptor() => ['pipe', 'w']] + [0 => $stdin, 1 => STDERR, 2 => STDERR];
    }

    /**
     * Where a process that another one started writes its answers
     *
     * @return resource
     */
    public static function getAnswers(): mixed
    {
        if (self::$answers === null) {
            $descriptor = self::getAnswersDescriptor();
            $answers = $descriptor === 1 ? STDOUT : @fopen('php://fd/' . $descriptor, 'w');
            self::$answers = $answers === false ? STDERR : $answers;
        }

        return self::$answers;
    }
}
