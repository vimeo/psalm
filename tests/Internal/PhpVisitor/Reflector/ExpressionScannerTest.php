<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\PhpVisitor\Reflector;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Tests\TestCase;

use function getcwd;

use const DIRECTORY_SEPARATOR;

final class ExpressionScannerTest extends TestCase
{
    /**
     * @param list<array{string, string, int|string|null}> $expected
     */
    #[DataProvider('providerParamCalls')]
    public function testParamCalls(string $code, string $function_id, array $expected): void
    {
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, $code);

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFilesToDeepScan([$file_path => $file_path]);
        $codebase->scanFiles();

        self::assertSame(
            $expected,
            $codebase->file_storage_provider->get($file_path)->functions[$function_id]->param_calls,
        );
    }

    /**
     * @return iterable<string, array{string, string, list<array{string, string, int|string|null}>}>
     * @psalm-pure
     */
    public static function providerParamCalls(): iterable
    {
        yield 'aParameterPassedToBuiltinFunctions' => [
            '<?php
                /** @param list<string> $list */
                function f(array $list, string $s, object $o): int {
                    if (in_array($s, $list, true) || \is_object($o)) {
                        return strlen($s);
                    }

                    return count($list) + array_sum(array_map(strlen(...), $list));
                }',
            'f',
            [],
        ];

        yield 'aParameterPassedToABuiltinFunctionInANamespace' => [
            '<?php
                namespace Ns;

                use function strlen;

                /** @param list<string> $list */
                function f(array $list, string $s): int {
                    // a function of the namespace may be declared with the name of a builtin one
                    return \count($list) + strlen($s) + count($list);
                }',
            'ns\f',
            [['list', 'ns\count', 0]],
        ];

        yield 'aParameterPassedToAFunctionOfTheProjectAndABuiltinOne' => [
            '<?php
                function reset_counter(object $o): void {}

                function f(object $o): string {
                    reset_counter($o);
                    \Ns\helper(o: $o);

                    return get_class($o) . spl_object_id($o);
                }',
            'f',
            [['o', 'reset_counter', 0], ['o', 'ns\helper', 'o']],
        ];
    }
}
