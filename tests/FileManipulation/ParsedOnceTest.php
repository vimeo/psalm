<?php

declare(strict_types=1);

namespace Psalm\Tests\FileManipulation;

use ArrayObject;
use PHPUnit\Framework\Attributes\TestWith;
use Psalm\Context;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\Providers;
use Psalm\Progress\Progress;
use Psalm\Tests\DeferredAnalyzerTestCase;
use Psalm\Tests\TestConfig;

use function str_starts_with;

final class ParsedOnceTest extends DeferredAnalyzerTestCase
{
    #[TestWith([
        'MissingParamType',
        '<?php
            final class Api {
                public function a($id, $name): void { echo $id, $name; }
                public function b($id): void { echo $id; }
                public function c($id): void { echo $id; }
            }

            function call(Api $api, int $i, string $s): void {
                $api->a($i, $s);
                $api->b($i);
                $api->c($s);
            }',
    ])]
    #[TestWith([
        'MissingPureAnnotation',
        '<?php
            function a(int $i): int { return $i + 1; }
            function b(int $i): int { return $i + 2; }
            function c(int $i): int { return $i + 3; }
            function d(int $i): int { return $i + 4; }',
    ])]
    #[TestWith([
        'MissingImmutableAnnotation',
        '<?php
            final class A { public string $name = ""; }
            final class B { public string $name = ""; }
            final class C { public string $name = ""; }
            final class D { public string $name = ""; }',
    ])]
    public function testFileIsNotParsedAgainForEachFix(string $issue, string $contents): void
    {
        $file_path = self::$src_dir_path . 'somefile.php';
        /** @var ArrayObject<int, string> $parsed */
        $parsed = new ArrayObject();

        $progress = $this->createStub(Progress::class);
        $progress->method('debug')->willReturnCallback(
            static function (string $message) use ($file_path, $parsed): void {
                if (str_starts_with($message, 'Parsing ' . $file_path)) {
                    $parsed->append($message);
                }
            },
        );

        $this->project_analyzer = new ProjectAnalyzer(
            new TestConfig(),
            new Providers($this->file_provider),
            progress: $progress,
        );
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->project_analyzer->setIssuesToFix([$issue => true]);
        $this->project_analyzer->alterCodeAfterCompletion(false, false);

        $this->addFile($file_path, $contents);
        $this->analyzeFile($file_path, new Context());
        $this->project_analyzer->consolidateAnalyzedData();

        // once by the scan, once by the analysis, and twice by the fixes, which keep the statements from the second time
        $this->assertCount(4, $parsed);
    }
}
