<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Codebase;

use PHPUnit\Framework\Attributes\TestWith;
use Psalm\Storage\ClassLikeStorage;
use Psalm\Storage\FunctionLikeStorage;
use Psalm\Tests\TestCase;

use function getcwd;

use const DIRECTORY_SEPARATOR;

/**
 * A class-like scanned again after the codebase was populated, like a file the scan first only read the declarations
 * of, gets a new storage: the class-likes populated from the old one are populated again from the new one.
 */
final class ClassLikeRescanTest extends TestCase
{
    public function testAParentScannedAgainKeepsTheChildrenPopulatedBefore(): void
    {
        $this->scanThenScanAgain(
            ['Base.php' => '<?php class Base {}', 'Child.php' => '<?php final class Child extends Base {}'],
            'Base.php',
        );

        $base = $this->project_analyzer->getCodebase()->classlike_storage_provider->get('base');
        $this->assertTrue(($base->flags & ClassLikeStorage::HAS_CHILDREN) !== 0);
        $this->assertSame(['child' => true], $base->dependent_classlikes);
    }

    public function testAnInterfaceScannedAgainKeepsTheClassesPopulatedBefore(): void
    {
        $this->scanThenScanAgain(
            ['I.php' => '<?php interface I {}', 'C.php' => '<?php final class C implements I {}'],
            'I.php',
        );

        $this->assertSame(
            ['c' => true],
            $this->project_analyzer->getCodebase()->classlike_storage_provider->get('i')->dependent_classlikes,
        );
    }

    /**
     * The taint analysis records all the descendants of a class on it, else only the direct ones
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testAMethodScannedAgainIsStillOverriddenInAGrandChild(bool $taint_analysis): void
    {
        $this->project_analyzer->getConfig()->run_taint_analysis = $taint_analysis;

        $this->scanThenScanAgain(
            [
                'Base.php' => '<?php class Base { public function name(): string { return "base"; } }',
                'Child.php' => '<?php class Child extends Base {}',
                'GrandChild.php' => '<?php final class GrandChild extends Child {'
                    . ' public function name(): string { return "grandchild"; } }',
            ],
            'Base.php',
        );

        $this->assertTrue(
            ($this->project_analyzer->getCodebase()->classlike_storage_provider->get('base')->methods['name']
                ->flags & FunctionLikeStorage::OVERRIDDEN_SOMEWHERE) !== 0,
        );
    }

    /**
     * @param array<string, string> $files
     */
    private function scanThenScanAgain(array $files, string $file_scanned_again): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        foreach ($files as $name => $contents) {
            $this->file_provider->registerFile($src . $name, $contents);
            $codebase->scanner->addFilesToShallowScan([$src . $name => $src . $name]);
        }

        $codebase->scanFiles();

        $codebase->scanner->addFilesToDeepScan([$src . $file_scanned_again => $src . $file_scanned_again]);
        $codebase->scanFiles();
    }
}
