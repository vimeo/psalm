<?php

declare(strict_types=1);

namespace Psalm\Tests\Internal\Codebase;

use Override;
use PHPUnit\Framework\Attributes\TestWith;
use Psalm\Plugin\EventHandler\AfterClassLikeVisitInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeVisitEvent;
use Psalm\PluginRegistrationSocket;
use Psalm\Tests\TestCase;
use Psalm\Type\TaintKind;

use function getcwd;
use function str_contains;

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
        $this->assertTrue($base->has_children);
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
            $this->project_analyzer->getCodebase()->classlike_storage_provider->get('base')->methods['name']
                ->overridden_somewhere,
        );
    }

    public function testAParentScannedAfterItsChildGivesItItsPluginPropertyTaintSources(): void
    {
        $codebase = $this->project_analyzer->getCodebase();
        $codebase->config->run_taint_analysis = true;
        $src = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $handler = new class implements AfterClassLikeVisitInterface {
            #[Override]
            public static function afterClassLikeVisit(AfterClassLikeVisitEvent $event): void
            {
                $doc_comment = (string) $event->getStmt()->getDocComment()?->getText();

                if (str_contains($doc_comment, '@none')) {
                    $event->getStorage()->addPropertyReadTaintSource('email', 0);
                } elseif (str_contains($doc_comment, '@pii')) {
                    $event->getStorage()->addPropertyReadTaintSource('email', TaintKind::PII);
                }
            }
        };
        (new PluginRegistrationSocket($codebase->config, $codebase))->registerHooksFromClass($handler::class);
        $codebase->config->initializePlugins($this->project_analyzer);

        $files = [
            'HasEmail.php' => '<?php /** @pii */ interface HasEmail {}',
            'Child.php' => '<?php final class Child extends Base implements HasEmail {}',
            'Base.php' => '<?php /** @none */ class Base {}',
        ];

        // the child is populated once without its parent, then again with it
        foreach ($files as $name => $contents) {
            $this->file_provider->registerFile($src . $name, $contents);
            $codebase->scanner->addFilesToShallowScan([$src . $name => $src . $name]);
            $codebase->scanFiles();
        }

        $this->assertSame(
            ['email' => 0],
            $codebase->classlike_storage_provider->get('child')->plugin_property_taint_sources,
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
