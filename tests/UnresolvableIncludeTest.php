<?php

declare(strict_types=1);

namespace Psalm\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;

final class UnresolvableIncludeTest extends TestCase
{
    #[DataProvider('providerUnresolvableInclude')]
    public function testShouldThrowUnresolvableInclude(string $code, int $expectedExceptionLine): void
    {
        $this->addFile('somefile.php', $code);
        $context = new Context();

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage("UnresolvableInclude - somefile.php:$expectedExceptionLine:");

        $this->analyzeFile('somefile.php', $context);
    }

    public function testIncludeOfDeprecatedBuiltInConstant(): void
    {
        // PHP 8.4+ reports ASSERT_ACTIVE as deprecated when its value is read
        $this->addFile('somefile.php', '<?php
            include ASSERT_ACTIVE;
        ');
        $this->project_analyzer->getConfig()->setCustomErrorLevel('DeprecatedConstant', Config::REPORT_SUPPRESS);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UnresolvableInclude - somefile.php:2:');

        $this->withErrorsThrown(fn() => $this->analyzeFile('somefile.php', new Context()));
    }

    /**
     * @return array<string,array{code:string,expectedExceptionLine:int}>
     * @psalm-pure
     */
    public static function providerUnresolvableInclude(): array
    {
        return [
            'basic' => [
                'code' => '<?php
                    function requireFile(string $s) : void {
                        require_once($s);
                    }
                ',
                'expectedExceptionLine' => 3,
            ],
            'file_exists_negated_in_an_and_condition' => [
                'code' => '<?php
                    function requireFile(string $s, bool $flag) : void {
                        if ($flag && !file_exists($s)) {
                            require_once($s);
                        }
                    }
                ',
                'expectedExceptionLine' => 4,
            ],
            'file_exists_negated_in_the_operand_before' => [
                'code' => '<?php
                    function requireFile(string $s, bool $flag) : bool {
                        return $flag && !file_exists($s) && (bool) require $s;
                    }
                ',
                'expectedExceptionLine' => 3,
            ],
            'file_exists_in_a_negated_and_before' => [
                'code' => '<?php
                    function requireFile(string $s, bool $flag) : bool {
                        return !(file_exists($s) && $flag) && (bool) require $s;
                    }
                ',
                'expectedExceptionLine' => 3,
            ],
            'file_exists_of_a_variable_assigned_in_a_later_operand' => [
                'code' => '<?php
                    function requireFile(string $s) : bool {
                        return file_exists($s) && ($s = $s . "x") !== "y" && (bool) require $s;
                    }
                ',
                'expectedExceptionLine' => 3,
            ],
            'file_exists_of_a_variable_assigned_in_a_later_operand_of_a_condition' => [
                'code' => '<?php
                    function requireFile(string $s, bool $flag) : void {
                        if (file_exists($s) && $flag && ($s = $s . "x") !== "y" && require $s) {
                            echo "required";
                        }
                    }
                ',
                'expectedExceptionLine' => 3,
            ],
            'file_exists_of_an_offset_of_an_array_assigned_in_a_later_operand' => [
                'code' => '<?php
                    /** @param array{f: string} $a */
                    function requireFile(array $a) : bool {
                        return file_exists($a["f"]) && ($a = ["f" => "x" . rand(0, 1)]) && (bool) require $a["f"];
                    }
                ',
                'expectedExceptionLine' => 4,
            ],
            'file_exists_of_a_property_written_by_a_later_operand' => [
                'code' => '<?php
                    final class Loader {
                        private string $file = "a";

                        private function next() : bool {
                            $this->file = "b" . rand(0, 1);

                            return true;
                        }

                        public function load() : bool {
                            return file_exists($this->file) && $this->next() && (bool) require $this->file;
                        }
                    }
                ',
                'expectedExceptionLine' => 12,
            ],
            'file_exists_in_an_or_condition' => [
                'code' => '<?php
                    function requireFile(string $s, bool $flag) : void {
                        if ($flag || file_exists($s)) {
                            require_once($s);
                        }
                    }
                ',
                'expectedExceptionLine' => 4,
            ],
        ];
    }

    #[DataProvider('providerNoUnresolvableInclude')]
    public function testShouldNotThrowUnresolvableInclude(string $code): void
    {
        $this->addFile('somefile.php', $code);

        $context = new Context();

        $this->analyzeFile('somefile.php', $context);
    }


    /**
     * @return array<string,array{code:string}>
     * @psalm-pure
     */
    public static function providerNoUnresolvableInclude(): array
    {
        return [
            'github_issue_908_file_exists' => [
                'code' => '<?php
                    function requireFile(string $s) : void {
                        if (file_exists($s)) {
                            require_once($s);
                        }
                    }
                ',
            ],
            'github_issue_3241_file_exists_of_a_constant' => [
                'code' => '<?php
                    define("SOME_PATH", (string) getenv("SOME_PATH"));

                    if (is_file(SOME_PATH)) {
                        require_once SOME_PATH;
                    }
                ',
            ],
            'github_issue_3241_file_exists_in_an_and_condition' => [
                'code' => '<?php
                    function requireFile(string $s, bool $flag) : void {
                        if ($flag && file_exists($s)) {
                            require_once($s);
                        }

                        if (is_file($s) && $flag) {
                            require_once($s);
                        }
                    }

                    define("SOME_PATH", (string) getenv("SOME_PATH"));

                    if (defined("SOME_PATH") && SOME_PATH && file_exists(SOME_PATH)) {
                        require_once SOME_PATH;
                    }
                ',
            ],
            'file_exists_in_an_operand_before' => [
                'code' => '<?php
                    function requireFile(string $s) : bool {
                        return file_exists($s) && (bool) require $s;
                    }

                    function requireFileOnFlag(string $s, bool $flag) : bool {
                        return $flag && is_file($s) && (bool) require $s;
                    }

                    function requireSilencedCheck(string $s, bool $flag) : bool {
                        return $flag && @file_exists($s) && (bool) require $s;
                    }

                    function isNotEmpty(string $s) : bool {
                        return $s !== "";
                    }

                    /**
                     * @param mixed $s
                     * @psalm-suppress MixedArgument the check converts it
                     */
                    function requireConvertedArgument($s) : void {
                        if (file_exists($s) && isNotEmpty($s) && require $s) {
                            echo "required";
                        }
                    }

                    function requireAssignedFile(string $dir, bool $flag) : bool {
                        return $flag && ($s = trim($dir)) !== "" && file_exists($s) && (bool) require $s;
                    }

                    function requireFileInACondition(?string $s) : void {
                        if ($s !== null && file_exists($s) && require $s) {
                            echo "required";
                        }
                    }
                ',
            ],
            'github_issue_4788_is_file' => [
                'code' => '<?php
                    function requireFile(string $s) : void {
                        if (is_file($s)) {
                            require_once($s);
                        }
                    }
                ',
            ],
        ];
    }
}
