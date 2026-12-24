<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PhpParser\Comment;
use PhpParser\Node;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\IssueBuffer;

use function array_column;
use function array_map;
use function array_values;
use function implode;
use function range;
use function sort;
use function substr;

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
        yield 'method left open' => [
            "<?php\nclass A {\n    function a() {\n        if (1) {}\n    }\n}\n",
            "<?php\nclass A {\n    function a() {\n        if (1) {\n    }\n}\n",
            ['5: Syntax error, unexpected EOF on line 5'],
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

    public function testMethodLeftOpenKeepsTheMethodsOfItsClassWhileItIsTyped(): void
    {
        $code = static fn(string $body): string
            => "<?php\nclass A {\n    function a() {}\n    function b() {\n        $body\n    }\n}\n";
        $this->file_provider->registerFile($this->file, $code('if (1) {}'));
        $this->getStatements(true);

        foreach (range(1, 8) as $condition) {
            $this->file_provider->setContents($this->file, $code("if ($condition) {"));
            $stmts = $this->getStatements(true);

            $this->assertInstanceOf(Stmt\Class_::class, $stmts[0], "$condition");
            $this->assertCount(2, $stmts[0]->getMethods(), "$condition");
            $this->assertStringEndsWith("\n    }", $this->getCode($stmts[0]->getMethods()[1]), "$condition");
        }
    }

    #[DataProvider('providerLineEndings')]
    public function testMethodWithTwoUnfinishedPropertyFetches(string $line_ending): void
    {
        $code = static fn(string $separator, string $value): string => "<?php\nclass A {\n    function a() {\n"
            . "        \$first$separator\n        if (1) {}\n        \$second$separator\n        if (2) {}\n"
            . "        return $value;\n    }\n}\n";
        $this->file_provider->registerFile($this->file, $code(';', '1'));
        $this->getStatements(true);
        $this->file_provider->setContents($this->file, $code('->' . $line_ending, '1'));

        $fetches = array_map(
            fn(PropertyFetch $fetch): string => $this->getCode($fetch),
            (new NodeFinder())->findInstanceOf($this->getStatements(true), PropertyFetch::class),
        );

        $this->assertSame(['$first->', '$second->'], $fetches);
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerLineEndings(): iterable
    {
        yield 'LF' => [''];
        yield 'CRLF' => ["\r"];
    }

    #[DataProvider('providerEditsOfAMethod')]
    public function testEditOfAMethodGivesTheStatementsOfTheWholeFile(string $old_body, string $new_body): void
    {
        $code = static fn(string $body): string => "<?php\n/** before */\nclass A {\n    /** a */\n    function a() {\n"
            . $body . "    }\n\n    /** b */\n    function b() {\n        // c\n        echo 2;\n    }\n}\n"
            . "/** after */\nfunction f() {}\n";
        $this->file_provider->registerFile($this->file, $code($old_body));
        $this->getStatements(true);
        $this->file_provider->setContents($this->file, $code($new_body));

        $edited = $this->getStatements(true);

        $this->assertSame([], $this->takeErrors());
        $this->assertSame(
            self::describe(StatementsProvider::parseStatements($code($new_body), 7_04_00)),
            self::describe($edited),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerEditsOfAMethod(): iterable
    {
        yield 'a line' => ["        echo 1;\n", "        echo 12;\n"];
        yield 'two places' => [
            "        echo 1;\n        foo();\n        echo 1;\n",
            "        echo 12;\n        foo();\n\n        echo 12;\n",
        ];
        yield 'as many characters on one more line' => ["        echo 1;\n", "\n       echo 1;\n"];
        yield 'a class that starts in the method' => [
            "        echo 1;\n",
            "    }\n}\nclass B {\n    function c() {\n        echo 1;\n",
        ];
        yield 'a method that starts in the method' => [
            "        echo 1;\n",
            "    }\n    function c() {\n        echo 1;\n",
        ];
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

    private function getCode(Node $node): string
    {
        return substr(
            $this->file_provider->getContents($this->file),
            $node->getStartFilePos(),
            $node->getEndFilePos() + 1 - $node->getStartFilePos(),
        );
    }

    /**
     * @param list<Stmt> $stmts
     * @return list<string> the class, the line and the position of each node and of its comments
     */
    private static function describe(array $stmts): array
    {
        return array_values(array_map(
            static fn(Node $node): string => implode(' ', [
                $node->getType(),
                $node->getStartLine(),
                $node->getStartFilePos(),
                $node->getEndFilePos(),
                ...array_map(
                    static fn(Comment $comment): string
                        => $comment->getText() . $comment->getStartLine() . ':' . $comment->getStartFilePos(),
                    $node->getComments(),
                ),
            ]),
            (new NodeFinder())->find($stmts, static fn(Node $_node): bool => true),
        ));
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
