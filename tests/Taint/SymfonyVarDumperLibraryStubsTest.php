<?php

declare(strict_types=1);

namespace Psalm\Tests\Taint;

use Override;

/**
 * The stub of stubs/libraries for symfony/var-dumper, which Psalm loads because the code below declares functions of the
 * package, as its autoloaded file does
 */
final class SymfonyVarDumperLibraryStubsTest extends LibraryStubsTestCase
{
    /**
     * @psalm-pure
     */
    #[Override]
    protected static function getLibraries(): string
    {
        return '<?php
            if (!function_exists("dump")) {
                function dump(mixed ...$vars): mixed {
                    return $vars[0] ?? null;
                }
            }

            if (!function_exists("dd")) {
                function dd(mixed ...$vars): never {
                    exit(1);
                }
            }';
    }

    /**
     * @return array<string, array{string, list<string>}>
     * @psalm-pure
     */
    #[Override]
    public static function providerTaints(): array
    {
        return [
            'personalData' => [
                '<?php
                    /** @psalm-taint-source pii */
                    function email(): string { return ""; }

                    function show(): void {
                        dump(email());
                        dump("user", ["email" => email()]);
                        dump(hash("sha256", email()));
                    }

                    function stop(): never {
                        dd(email());
                    }',
                [
                    'TaintedPii on line 12',
                    'TaintedPii on line 6',
                    'TaintedPii on line 7',
                ],
            ],
            'secrets' => [
                '<?php
                    /** @psalm-taint-source user_secret */
                    function password(): string { return ""; }

                    /** @psalm-taint-source system_secret */
                    function apiKey(): string { return ""; }

                    function show(): void {
                        dump(password());
                    }

                    function stop(): never {
                        dd(apiKey());
                    }',
                [
                    'TaintedSystemSecret on line 13',
                    'TaintedUserSecret on line 9',
                ],
            ],
            'escapedOutputAndReturnedValue' => [
                '<?php
                    function show(): void {
                        $name = (string) $_GET["name"];
                        dump($name);
                        echo (string) dump($name);
                    }',
                [
                    'TaintedHtml on line 5',
                    'TaintedTextWithQuotes on line 5',
                ],
            ],
        ];
    }
}
