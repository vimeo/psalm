<?php

declare(strict_types=1);

namespace Psalm\Tests;

use ErrorException;
use Override;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psalm\Config;
use Psalm\Context;
use Psalm\Internal\Analyzer\FileAnalyzer;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\CacheIdentity;
use Psalm\Internal\Codebase\MutationLevelResolver;
use Psalm\Internal\Provider\FakeFileProvider;
use Psalm\Internal\Provider\Providers;
use Psalm\Internal\RuntimeCaches;
use Psalm\Internal\Type\TypeParser;
use Psalm\Internal\Type\TypeTokenizer;
use Psalm\Internal\VersionUtils;
use Psalm\IssueBuffer;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;
use Psalm\Type\Union;
use Throwable;

use function array_filter;
use function count;
use function define;
use function defined;
use function error_reporting;
use function getcwd;
use function implode;
use function ini_set;
use function is_string;
use function preg_match;
use function preg_quote;
use function restore_error_handler;
use function set_error_handler;

use const ARRAY_FILTER_USE_KEY;
use const DIRECTORY_SEPARATOR;
use const E_ALL;

abstract class TestCase extends BaseTestCase
{
    /**
     * Null keeps the analyzer's default PHP version.
     *
     * @var string|null
     */
    protected const ANALYSIS_PHP_VERSION = '7.4';

    protected static string $src_dir_path;

    /**
     * caused by phpunit using setUp() instead of __construct
     * could perhaps use psalm-plugin-phpunit once https://github.com/psalm/psalm-plugin-phpunit/issues/129
     * to remove this suppression
     *
     * @psalm-suppress PropertyNotSetInConstructor
     */
    protected ProjectAnalyzer $project_analyzer;

    /**
     * @psalm-suppress PropertyNotSetInConstructor
     */
    protected FakeFileProvider $file_provider;

    /**
     * @psalm-suppress PropertyNotSetInConstructor
     */
    protected Config $testConfig;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        ini_set('memory_limit', '-1');

        if (!defined('PSALM_VERSION')) {
            define('PSALM_VERSION', VersionUtils::getPsalmVersion());
        }

        if (!defined('PHP_PARSER_VERSION')) {
            define('PHP_PARSER_VERSION', VersionUtils::getPhpParserVersion());
        }

        parent::setUpBeforeClass();
        self::$src_dir_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
    }

    protected function makeConfig(): Config
    {
        return new TestConfig();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();

        RuntimeCaches::clearAll();

        $this->file_provider = new FakeFileProvider();
        $this->setUpProjectAnalyzer();
    }

    protected function setUpProjectAnalyzer(): void
    {
        $this->testConfig = $this->makeConfig();

        $providers = new Providers(
            $this->file_provider,
            new FakeParserCacheProvider(),
        );

        $this->project_analyzer = new ProjectAnalyzer(
            $this->testConfig,
            $providers,
        );
        $this->project_analyzer->getCodebase()->populator->may_share_equal_values = false;

        $php_version = static::ANALYSIS_PHP_VERSION;
        if ($php_version !== null) {
            $this->project_analyzer->setPhpVersion($php_version, 'tests');
        }
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-refs|write-globals
     */
    #[Override]
    public function tearDown(): void
    {
        unset($this->project_analyzer, $this->file_provider, $this->testConfig);
        RuntimeCaches::clearAll();
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addFile(string $file_path, string $contents): void
    {
        $this->file_provider->registerFile($file_path, $contents);
        $this->project_analyzer->getCodebase()->scanner->addFileToShallowScan($file_path);
    }

    /**
     * @psalm-capabilities read-props|write-this-props|write-props|write-refs
     */
    public function addStubFile(string $file_path, string $contents): void
    {
        $this->file_provider->registerFile($file_path, $contents);
        $this->project_analyzer->getConfig()->addStubFile($file_path);
    }

    public function analyzeFile(string $file_path, Context $context, bool $track_unused_suppressions = true, bool $taint_flow_tracking = false): void
    {
        $this->project_analyzer->initExtraFiles();
        $this->project_analyzer->initProjectFiles();
        $codebase = $this->project_analyzer->getCodebase();
        $settings = CacheIdentity::ofConfig($codebase->config);

        if ($taint_flow_tracking) {
            $this->project_analyzer->trackTaintedInputs();
        }

        $codebase->addFilesToAnalyze([$file_path => $file_path]);

        $codebase->scanFiles();

        $codebase->config->visitStubFiles($codebase);

        if ($codebase->alter_code) {
            $this->project_analyzer->interpretRefactors();
        }

        $this->project_analyzer->trackUnusedSuppressions();

        $file_analyzer = new FileAnalyzer(
            $this->project_analyzer,
            $file_path,
            $codebase->config->shortenFileName($file_path),
        );
        $file_analyzer->analyze($context);

        if ($codebase->taint_flow_graph) {
            $codebase->taint_flow_graph->connectSinksAndSources($codebase->progress);
        }

        MutationLevelResolver::resolve($this->project_analyzer);

        if ($track_unused_suppressions) {
            IssueBuffer::processUnusedSuppressions($codebase->file_provider);
        }

        $changed_settings = CacheIdentity::getChangedSettings($settings, $codebase->config);
        if ($changed_settings !== []) {
            self::fail(
                'The analysis changed what keys the caches: ' . implode(', ', $changed_settings)
                    . '. Set it before the caches are opened, or list it in CacheIdentity',
            );
        }
    }

    protected function getTestName(bool $withDataSet = true): string
    {
        return $withDataSet ? $this->nameWithDataSet() : $this->name();
    }

    public static function assertHasIssue(string $expected, string $message = ''): void
    {
        $issue_messages = [];
        $res = false;
        $issues = IssueBuffer::getIssuesData();
        foreach ($issues as $file_issues) {
            foreach ($file_issues as $issue) {
                $full_issue_message = $issue->type . ' - ' . $issue->file_name . ':' . $issue->line_from . ':' . $issue->column_from . ' - ' . $issue->message;
                $issue_messages[] = $full_issue_message;
                if (preg_match('/\b' . preg_quote($expected, '/') . '\b/', $full_issue_message)) {
                    $res = true;
                }
            }
        }
        if (!$message) {
            $message = "Failed asserting that issue with \"$expected\" was emitted.";
            if (count($issue_messages)) {
                $message .= "\n" . 'Other issues reported:' . "\n  - " . implode("\n  - ", $issue_messages);
            } else {
                $message .= ' No issues reported.';
            }
        }
        self::assertTrue($res, $message);
    }

    public static function assertArrayKeysAreStrings(array $array, string $message = ''): void
    {
        $validKeys = array_filter($array, 'is_string', ARRAY_FILTER_USE_KEY);
        self::assertTrue(count($array) === count($validKeys), $message);
    }

    public static function assertArrayKeysAreZeroOrString(array $array, string $message = ''): void
    {
        $isZeroOrString = /** @param mixed $key */ static fn($key): bool => $key === 0 || is_string($key);
        $validKeys = array_filter($array, $isZeroOrString, ARRAY_FILTER_USE_KEY);
        self::assertTrue(count($array) === count($validKeys), $message);
    }

    public static function assertArrayValuesAreArrays(array $array, string $message = ''): void
    {
        $validValues = array_filter($array, 'is_array');
        self::assertTrue(count($array) === count($validValues), $message);
    }

    public static function assertArrayValuesAreStrings(array $array, string $message = ''): void
    {
        $validValues = array_filter($array, 'is_string');
        self::assertTrue(count($array) === count($validValues), $message);
    }

    public static function assertStringIsParsableType(string $type, string $message = ''): void
    {
        if ($type === '') {
            //    Ignore empty types for now, as these are quite common for pecl libraries
            self::assertTrue(true);
        } else {
            $union = null;
            try {
                $tokens = TypeTokenizer::tokenize($type);
                $union = TypeParser::parseTokens($tokens);
            } catch (Throwable $_e) {
            }
            self::assertInstanceOf(Union::class, $union, $message);
        }
    }

    /** Runs the operation without PHP warnings, for code that warns on top of reporting a failure */
    protected function withoutWarnings(callable $operation): void
    {
        set_error_handler(static fn(): bool => true);
        try {
            $operation();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Runs the operation with PHP errors not silenced with @ thrown, as Psalm's error handler does
     * (PHPUnit lowers the reporting level while a test runs)
     *
     * @template T
     * @param callable():T $operation
     * @return T
     */
    protected function withErrorsThrown(callable $operation): mixed
    {
        $error_reporting = error_reporting(E_ALL);
        set_error_handler(static function (int $error_code, string $error_message): bool {
            if ($error_code & error_reporting()) {
                throw new ErrorException($error_message, 0, $error_code);
            }

            return false;
        });
        try {
            return $operation();
        } finally {
            restore_error_handler();
            error_reporting($error_reporting);
        }
    }
}
