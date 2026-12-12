<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\InlineHTML;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\IssueBuffer;

use function array_column;

final class StatementsProviderTest extends TestCase
{
    private const BROKEN = "<?php\nfunction f() {\n    echo 1\n}\n";

    // the parser recovers no statement from it
    private const UNPARSABLE = '<?php function';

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
            new ParserCacheProvider($this->testConfig, '', CacheMode::Memory),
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

    public function testStatementsAroundUnclosedBracketKeepTheirPositions(): void
    {
        $code = "<?php\nfunction f() {\n    /** @var int */\n    \$a = strlen(1\n}\nfunction g() {}\n";
        $this->file_provider->registerFile($this->file, $code);

        $stmts = $this->getStatements();

        $this->assertSame(['ParseError'], $this->takeIssueTypes());
        $this->assertCount(2, $stmts);
        $this->assertInstanceOf(Function_::class, $stmts[0]);
        $this->assertCount(1, $stmts[0]->stmts);
        $this->assertSame(25, $stmts[0]->stmts[0]->getDocComment()?->getStartFilePos());
        $this->assertSame(45, $stmts[0]->stmts[0]->getStartFilePos());
        $this->assertSame(57, $stmts[0]->stmts[0]->getEndFilePos());
        $this->assertSame(61, $stmts[1]->getStartFilePos());
        $this->assertSame(75, $stmts[1]->getEndFilePos());
    }

    public function testBracketLeftOpenBeforeInlineHtmlIsClosedInPhpCode(): void
    {
        $this->file_provider->registerFile(
            $this->file,
            "<?php\nfunction f() {\n    if (rand(0, 1)) { ?>x<?php\n}\nfunction g() {}\n",
        );

        $stmts = $this->getStatements();

        $this->assertSame(['ParseError'], $this->takeIssueTypes());
        $this->assertCount(2, $stmts);
        $this->assertInstanceOf(Function_::class, $stmts[0]);
        $this->assertInstanceOf(If_::class, $stmts[0]->stmts[0]);
        $this->assertInstanceOf(InlineHTML::class, $stmts[0]->stmts[0]->stmts[0]);
        $this->assertSame('x', $stmts[0]->stmts[0]->stmts[0]->value);
        $this->assertSame(54, $stmts[1]->getStartFilePos());
    }

    /**
     * @return list<Stmt>
     */
    private function getStatements(): array
    {
        return $this->statements_provider->getStatementsForFile($this->file, 7_04_00, false);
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
