<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PhpParser\Node\Stmt;
use Psalm\Config;
use Psalm\Internal\CacheMode;
use Psalm\Internal\Provider\ParserCacheProvider;
use Psalm\Internal\Provider\StatementsProvider;
use Psalm\IssueBuffer;

use function array_column;
use function array_keys;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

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

    /** A run diffs a changed file against the contents the persistent cache parsed in an earlier run */
    public function testChangedFileIsDiffedAgainstTheContentsOfTheEarlierRun(): void
    {
        $cache_directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-statements-diff-', true);
        $this->testConfig->cache_directory = $cache_directory;

        try {
            $this->file_provider->registerFile(
                $this->file,
                "<?php\nclass A {\n    public function f(): void {}\n    public function g(): void {}\n}\n",
            );
            $this->runWithPersistentCache();

            $this->file_provider->setContents(
                $this->file,
                "<?php\nclass A {\n    public function f(): void {}\n    public function g(): void { echo 1; }\n}\n",
            );

            // only the body of g() changed
            $this->assertSame(['a::g'], array_keys($this->runWithPersistentCache()[$this->file] ?? []));
        } finally {
            Config::removeCacheDirectory($cache_directory);
        }
    }

    /**
     * The cache is released on return, as removing its directory waits for its lock
     *
     * @return array<string, array<string, bool>> the members whose signature the change left alone
     */
    private function runWithPersistentCache(): array
    {
        $statements_provider = new StatementsProvider(
            $this->file_provider,
            new ParserCacheProvider($this->testConfig, ''),
        );
        $statements_provider->getStatementsForFile($this->file, 7_04_00, true);

        return $statements_provider->getUnchangedSignatureMembers();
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
