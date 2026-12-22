<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser\Node\Stmt;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\IssueBuffer;

use function array_column;
use function array_map;
use function sort;

final class StatementsProviderTest extends TestCase
{
    private const BROKEN = "<?php\nfunction f() {\n    echo 1\n}\n";

    // the parser recovers no statement from it
    private const UNPARSABLE = '<?php function f( {';

    private const FIXED = "<?php\nfunction f() {\n    echo 1;\n}\n";

    private string $file;

    private StatementsProvider $statements_provider;

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        $this->testConfig->throw_exception = false;
        $this->file = self::$src_dir_path . 'somefile.php';

        // only the issues of the files to analyze are reported
        $this->project_analyzer->getCodebase()->addFilesToAnalyze([$this->file => $this->file]);

        $this->statements_provider = new StatementsProvider(
            $this->file_provider,
            new ParserCacheProvider($this->testConfig, CacheMode::Memory),
        );
    }

    public function testParseErrorIsReportedOnEveryRunUntilTheFileIsFixed(): void
    {
        $this->file_provider->registerFile($this->file, self::BROKEN);

        for ($run = 1; $run <= 3; $run++) {
            $this->getStatements();

            $this->assertSame(['ParseError'], $this->takeIssueTypes(), "run $run");
        }

        $this->file_provider->setContents($this->file, self::FIXED);

        for ($run = 1; $run <= 2; $run++) {
            $this->getStatements();

            $this->assertSame([], $this->takeIssueTypes(), "fixed, run $run");
            $this->assertSame([], $this->statements_provider->getErrors(), "fixed, run $run");
        }
    }

    public function testFileWithoutStatementsIsFlaggedOnEveryRun(): void
    {
        $this->file_provider->registerFile($this->file, self::UNPARSABLE);

        for ($run = 1; $run <= 3; $run++) {
            $this->assertSame([], $this->getStatements(), "run $run");

            $this->assertSame([$this->file => true], $this->statements_provider->getErrors(), "run $run");
        }
    }

    /**
     * @param list<string> $expected_errors
     */
    #[DataProvider('providerEditsOfABrokenFile')]
    public function testEditReportsTheParseErrorsOfTheWholeFile(
        string $before,
        string $after,
        array $expected_errors,
    ): void {
        $this->file_provider->registerFile($this->file, $before);
        $this->getStatements(true);
        IssueBuffer::clear();

        $this->file_provider->setContents($this->file, $after);

        for ($run = 1; $run <= 2; $run++) {
            $this->getStatements(true);

            $this->assertSame($expected_errors, $this->takeErrors(), "run $run");
        }
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     * @psalm-pure
     */
    public static function providerEditsOfABrokenFile(): iterable
    {
        $broken = "    function broken() {\n        echo 1\n    }\n";
        $error = "Syntax error, unexpected '}', expecting ';' on line ";

        yield 'method after the error' => [
            "<?php\nclass A {\n{$broken}    function b() {\n        echo 2;\n    }\n}\n",
            "<?php\nclass A {\n{$broken}    function b() {\n        echo 23;\n    }\n}\n",
            ["5: {$error}5"],
        ];
        yield 'method before the error gets a line' => [
            "<?php\nclass A {\n    function b() {\n        echo 2;\n    }\n{$broken}}\n",
            "<?php\nclass A {\n    function b() {\n        echo 2;\n        echo 3;\n    }\n{$broken}}\n",
            ["9: {$error}9"],
        ];
        yield 'method with the error, fixed' => [
            "<?php\nclass A {\n    function b() {\n        echo 2;\n    }\n{$broken}}\n",
            "<?php\nclass A {\n    function b() {\n        echo 2;\n    }\n"
                . "    function broken() {\n        echo 1;\n    }\n}\n",
            [],
        ];
        yield 'second method broken after the first' => [
            "<?php\nclass A {\n{$broken}    function b() {\n        echo 2;\n    }\n}\n",
            "<?php\nclass A {\n{$broken}    function b() {\n        echo 2\n    }\n}\n",
            ["5: {$error}5", "8: {$error}8"],
        ];
        yield 'static constructor renamed' => [
            "<?php\nclass A {\n    static function __construct() {\n        echo 1;\n    }\n}\n",
            "<?php\nclass A {\n    static function create() {\n        echo 1;\n    }\n}\n",
            [],
        ];
        yield 'method after an incomplete constant' => [
            "<?php\nclass A {\n    const X = 1\n    function b() {\n        echo 2;\n    }\n}\n",
            "<?php\nclass A {\n    const X = 1\n    function b() {\n        echo 23;\n    }\n}\n",
            ["4: Syntax error, unexpected T_FUNCTION, expecting ';' on line 4"],
        ];
        yield 'method of a file with a duplicate import' => [
            "<?php\nuse X\\Foo;\nuse Y\\Foo;\nclass A {\n    function b() {\n        echo 2;\n    }\n}\n",
            "<?php\nuse X\\Foo;\nuse Y\\Foo;\nclass A {\n    function b() {\n        echo 23;\n    }\n}\n",
            ['3: Cannot use Y\Foo as Foo because the name is already in use on line 3'],
        ];
        yield 'error added below a method that gets a line' => [
            "<?php\nclass A {\n    function b() {\n        echo 2;\n    }\n"
                . "    function broken() {\n        echo 1;\n    }\n}\n",
            "<?php\nclass A {\n    function b() {\n        echo 2;\n        echo 3;\n    }\n{$broken}}\n",
            ["9: {$error}9"],
        ];
        yield 'error added with a change outside the methods' => [
            "<?php\nclass A {\n    function broken() {\n        echo 1;\n    }\n    const X = 1;\n}\n",
            "<?php\nclass A {\n{$broken}    const X = 2;\n}\n",
            ["5: {$error}5"],
        ];
        yield 'method left open with a change outside the methods' => [
            "<?php\nclass A {\n    function a() {\n        if (1) {}\n    }\n    const X = 1;\n    const Y = 1;\n}\n",
            "<?php\nclass A {\n    function a() {\n        if (1) {\n    }\n    const X = 2;\n    const Y = 1;\n}\n",
            [
                '6: Syntax error, unexpected T_CONST on line 6',
                '9: Syntax error, unexpected EOF on line 9',
            ],
        ];
    }

    public function testMethodLeftOpenKeepsItsClassWhileItIsTyped(): void
    {
        $code = static fn(string $condition): string
            => "<?php\nclass A {\n    function a() {\n        if ($condition) {\n    }\n}\n";
        $closed = "<?php\nclass A {\n    function a() {\n        if (1) {}\n    }\n}\n";
        $this->file_provider->registerFile($this->file, $closed);
        $this->getStatements(true);

        foreach (['1', '12'] as $condition) {
            $this->file_provider->setContents($this->file, $code($condition));

            $this->assertCount(1, $this->getStatements(true), $condition);
            $this->assertCount(1, $this->takeErrors(), $condition);
        }
    }

    public function testReadingTheStatementsAgainKeepsTheDiffOfTheFile(): void
    {
        $this->file_provider->registerFile($this->file, "<?php\nfunction a() { echo 1; }\nfunction b() {}\n");
        $this->getStatements(true);
        $this->file_provider->setContents($this->file, "<?php\nfunction a() { echo 1234; }\nfunction b() {}\n");
        $this->getStatements(true);
        $diff_map = $this->statements_provider->getDiffMap();
        $deletion_ranges = $this->statements_provider->getDeletionRanges();
        $this->assertNotSame([$this->file => []], $diff_map);

        $this->getStatements(true);

        $this->assertSame($diff_map, $this->statements_provider->getDiffMap());
        $this->assertSame($deletion_ranges, $this->statements_provider->getDeletionRanges());
    }

    /**
     * @return list<Stmt>
     */
    private function getStatements(bool $do_diff = false): array
    {
        return $this->statements_provider->getStatementsForFile($this->file, 7_04_00, $do_diff);
    }

    /**
     * @return list<string> the line and the message of each issue, sorted
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function takeErrors(): array
    {
        $errors = array_map(
            static fn(IssueData $issue): string => $issue->line_from . ': ' . $issue->message,
            IssueBuffer::clear()[$this->file] ?? [],
        );
        sort($errors);

        return $errors;
    }

    /**
     * @return list<string>
     * @psalm-capabilities read-props|write-this-props|write-refs
     */
    private function takeIssueTypes(): array
    {
        return array_column(IssueBuffer::clear()[$this->file] ?? [], 'type');
    }
}
