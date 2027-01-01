<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psalm\Internal\Cli\LanguageServer;
use Psalm\Internal\CliUtils;

final class LanguageServerOnchangeLineLimitTest extends TestCase
{
    /**
     * @param list<string> $args
     */
    #[DataProvider('provideArguments')]
    public function testOnchangeLineLimit(array $args, ?int $expected): void
    {
        $options = CliUtils::getOptions($args, [], ['disable-on-change::', 'tcp:']);

        $this->assertSame($expected, LanguageServer::getOnchangeLineLimit($options));
    }

    /**
     * @return iterable<string, array{list<string>, ?int}>
     * @psalm-pure
     */
    public static function provideArguments(): iterable
    {
        yield 'not given' => [[], null];
        yield 'not given, other options' => [['--tcp=127.0.0.1:1234'], null];
        yield 'without a value' => [['--disable-on-change'], 0];
        yield 'without a value, before another option' => [['--disable-on-change', '--tcp=127.0.0.1:1234'], 0];
        yield 'with a line count' => [['--disable-on-change=500'], 500];
        yield 'with 0' => [['--disable-on-change=0'], 0];
        yield 'with a value that is not a number' => [['--disable-on-change=abc'], null];
    }
}
