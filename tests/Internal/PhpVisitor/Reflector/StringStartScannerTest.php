<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\PhpVisitor\Reflector;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Codebase;
use Psalm\Tests\TestCase;

use function getcwd;

use const DIRECTORY_SEPARATOR;

final class StringStartScannerTest extends TestCase
{
    /**
     * @param array<string, string> $expected
     */
    #[DataProvider('providerClassStarts')]
    public function testClassStarts(string $code, string $class, array $expected): void
    {
        $codebase = $this->scan($code);

        self::assertSame($expected, $codebase->classlike_storage_provider->get($class)->details?->string_starts ?? []);
    }

    #[DataProvider('providerFunctionStarts')]
    public function testFunctionStarts(string $code, string $function_id, ?string $expected): void
    {
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'somefile.php';
        $codebase = $this->scan($code);

        self::assertSame(
            $expected,
            $codebase->file_storage_provider->get($file_path)->functions[$function_id]->details?->return_string_start,
        );
    }

    /**
     * @return iterable<string, array{string, string, array<string, string>}>
     * @psalm-pure
     */
    public static function providerClassStarts(): iterable
    {
        yield 'theReturnsOfTheClosuresAndFunctionsOfAMethodAreNotItsOwn' => [
            '<?php
                class A {
                    public function key(): string {
                        $f = function (): string {
                            return "other";
                        };
                        function g(): string {
                            return "other";
                        }
                        if (rand(0, 1)) {
                            return "lock_a";
                        }
                        return "lock_b";
                    }
                }',
            'A',
            ['m:key' => "Llock_a\1Llock_b"],
        ];

        yield 'aMethodIsAGeneratorByItsOwnYieldsOnly' => [
            '<?php
                class A {
                    public function generator() {
                        yield 1;
                        return "a";
                    }

                    public function notGenerator(): string {
                        $g = function () {
                            yield 1;
                        };
                        return "b";
                    }
                }',
            'A',
            ['m:notgenerator' => 'Lb'],
        ];

        yield 'theMagicConstantsOfTheClosuresOfAMethodAreNotItsOwn' => [
            '<?php
                class A {
                    private string $own;
                    private string $closure;

                    public function __construct() {
                        $this->own = __FUNCTION__;
                        $f = function (): void {
                            $this->closure = __FUNCTION__;
                        };
                    }
                }',
            'A',
            ['p:own' => 'L__construct'],
        ];

        yield 'theCallsOfAClassDeclaredInAMethodAreNotItsOwn' => [
            '<?php
                class A {
                    public function run(): object {
                        $this->called("a_");
                        return new class {
                            public function run(): void {
                                $this->called("b_");
                            }

                            private function called(string $s): void {}
                        };
                    }

                    private function called(string $s): void {}
                }',
            'A',
            ['a:called:0' => 'La_'],
        ];

        yield 'aPrivateMethodNamedByAStringOutsideTheMethods' => [
            '<?php
                class A {
                    private const CALLBACK = "named";

                    public function run(): void {
                        $this->called("a_");
                        $this->named("b_");
                    }

                    private function called(string $s): void {}

                    private function named(string $s): void {}
                }',
            'A',
            ['a:called:0' => 'La_'],
        ];
    }

    /**
     * @return iterable<string, array{string, string, ?string}>
     * @psalm-pure
     */
    public static function providerFunctionStarts(): iterable
    {
        yield 'theReturnsOfAFunctionDeclaredInAFunctionAreNotItsOwn' => [
            '<?php
                function f(): string {
                    function g(): string {
                        return "other";
                    }
                    return "lock_";
                }',
            'f',
            'Llock_',
        ];

        yield 'theItemsOfTheListAFunctionReturns' => [
            '<?php
                function keys(): array {
                    $keys = ["a_"];
                    $keys[] = "b_";
                    return $keys;
                }',
            'keys',
            "La_\1Lb_",
        ];
    }

    private function scan(string $code): Codebase
    {
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, $code);

        $codebase = $this->project_analyzer->getCodebase();
        $codebase->scanner->addFilesToDeepScan([$file_path => $file_path]);
        $codebase->scanFiles();

        return $codebase;
    }
}
