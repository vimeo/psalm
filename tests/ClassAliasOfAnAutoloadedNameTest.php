<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use Psalm\Config;
use Psalm\Context;
use Psalm\IssueBuffer;

use function array_column;
use function assert;
use function file_put_contents;
use function getcwd;
use function mkdir;
use function realpath;
use function substr;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;

/**
 * Class-likes of a library the autoloader finds, whose names a class_alias() may also give to other class-likes
 */
final class ClassAliasOfAnAutoloadedNameTest extends TestCase
{
    /** One directory for the class, a library directory under it for each test */
    private static string $root;

    private string $lib_dir;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-class-alias-', true);
    }

    #[Override]
    public static function tearDownAfterClass(): void
    {
        Config::removeCacheDirectory(self::$root);
        parent::tearDownAfterClass();
    }

    #[Override]
    public function setUp(): void
    {
        parent::setUp();
        $this->lib_dir = self::$root . DIRECTORY_SEPARATOR . uniqid('', true);
        mkdir($this->lib_dir, 0777, true);
    }

    public function testAClassExtendsTheClassOfItsNameWhereAConditionalAliasGivesTheNameToAMissingClass(): void
    {
        $this->writeLib('Event.php', '<?php
            namespace Lib;
            class Event {
                public function stopPropagation(): void {}
            }');
        $this->writeLib('StateMachineEvent.php', '<?php
            namespace Lib;
            if (!class_exists("Lib\Legacy\Event")) {
                class_alias("Lib\Legacy\Event", "Lib\Event");
            }
            class StateMachineEvent extends Event {}');
        $this->writeLib('TransitionEvent.php', '<?php
            namespace Lib;
            class TransitionEvent extends StateMachineEvent {}');

        $this->analyze('<?php
            final class Listener {
                public function on(Lib\TransitionEvent $e): void {
                    $e->stopPropagation();
                }
            }');
    }

    public function testAnInterfaceExtendsTheInterfaceOfItsNameWhereAConditionalAliasGivesTheNameToAMissingOne(): void
    {
        $this->writeLib('Stoppable.php', '<?php
            namespace Lib;
            interface Stoppable {
                public function stop(): void;
            }');
        $this->writeLib('Event.php', '<?php
            namespace Lib;
            if (!interface_exists("Lib\Legacy\Stoppable")) {
                class_alias("Lib\Legacy\Stoppable", "Lib\Stoppable");
            }
            interface Event extends Stoppable {}');
        $this->writeLib('TransitionEvent.php', '<?php
            namespace Lib;
            interface TransitionEvent extends Event {}');

        $this->analyze('<?php
            final class Listener {
                public function on(Lib\TransitionEvent $e): void {
                    $e->stop();
                }
            }');
    }

    public function testAnInterfaceExtendsTheInterfaceAnAliasInTheFileOfTheNameGivesItsName(): void
    {
        $this->writeLib('Runner.php', '<?php
            namespace Lib;
            interface Runner {
                public function run(): int;
            }');
        $this->writeLib('OldRunner.php', '<?php
            class_alias("Lib\Runner", "Lib\OldRunner");');
        $this->writeLib('Job.php', '<?php
            namespace Lib;
            interface Job extends OldRunner {}');

        $this->analyze('<?php
            function run(Lib\Job $job): Lib\Runner {
                echo $job->run();
                return $job;
            }');
    }

    public function testAClassExtendsTheClassAnAliasInTheFileOfTheNameGivesItsName(): void
    {
        $this->writeLib('Base.php', '<?php
            namespace Lib;
            class Base {
                public function hello(): string {
                    return "hi";
                }
            }');
        $this->writeLib('OldBase.php', '<?php
            class_alias("Lib\Base", "Lib\OldBase");');
        $this->writeLib('Kid.php', '<?php
            namespace Lib;
            class Kid extends OldBase {}');

        $this->analyze('<?php
            function hello(Lib\Kid $kid): Lib\Base {
                echo $kid->hello();
                return $kid;
            }');
    }

    public function testAClassImplementsTheInterfaceOfItsNameWhereAConditionalAliasGivesTheNameToAMissingOne(): void
    {
        $this->writeLib('Stoppable.php', '<?php
            namespace Lib;
            interface Stoppable {
                public function stop(): void;
            }');
        $this->writeLib('Event.php', '<?php
            namespace Lib;
            if (!interface_exists("Lib\Legacy\Stoppable")) {
                class_alias("Lib\Legacy\Stoppable", "Lib\Stoppable");
            }
            class Event implements Stoppable {
                public function stop(): void {}
            }');
        $this->writeLib('TransitionEvent.php', '<?php
            namespace Lib;
            final class TransitionEvent extends Event {}');

        $this->analyze('<?php
            function stop(Lib\TransitionEvent $e): void {
                $e->stop();
            }');
    }

    public function testTheAliasWinsOverTheDeclarationThatNeverRunsInTheFileOfTheName(): void
    {
        $this->writeLib('NewName.php', '<?php
            namespace Lib;
            class NewName {
                public function get(): string {
                    return "new!";
                }
            }
            class_alias(NewName::class, OldName::class);');
        $this->writeLib('OldName.php', '<?php
            namespace Lib;
            class_exists(NewName::class);
            if (false) {
                class OldName {}
            }');

        $this->analyze('<?php
            function get(Lib\OldName $o): Lib\NewName {
                echo $o->get();
                echo (new Lib\OldName())->get();
                return $o;
            }');
    }

    /**
     * The autoloader has loaded the alias, and has no file for its name. The analysis of the constructor needs the
     * storage of the closure, which only a deep scan of the file creates.
     */
    public function testAClassExtendsAnAliasTheAutoloaderLoaded(): void
    {
        $path = $this->lib_dir . DIRECTORY_SEPARATOR . 'LoadedBase.php';
        file_put_contents($path, '<?php
            namespace PsalmTestAliasLib;
            abstract class LoadedBase {
                protected int $n;
                public function __construct() {
                    $increment = function (int $i): int { return $i + 1; };
                    $this->n = $increment(1);
                }
            }
            class_alias(LoadedBase::class, "PsalmTestAliasLib\OldLoadedBase");');
        /** @psalm-suppress UnresolvableInclude */
        require_once $path;

        $this->analyze('<?php
            final class Kid extends PsalmTestAliasLib\OldLoadedBase {
                private string $s;
                public function __construct() {
                    parent::__construct();
                    $this->s = "s";
                }
                public function get(): string { return $this->s . (string) $this->n; }
            }');

        $this->assertTrue($this->project_analyzer->getCodebase()->scanner->getScannedFiles()[(string) realpath($path)]);
    }

    /**
     * The autoloader has run the file it finds for the old name, which gives it in a way that a scan can't follow
     */
    public function testAnOldNameAFileTheAutoloaderRanAliasesInALoopIsTheClassItNames(): void
    {
        $this->requireAliasesOfClient('PsalmTestLoopAliasLib', '');

        $this->analyze('<?php
            function get(PsalmTestLoopAliasLib\OldClient $client): PsalmTestLoopAliasLib\Client {
                echo $client->get();
                return $client;
            }');
    }

    public function testAnOldNameAFileTheAutoloaderRanAliasesInALoopKeepsTheDeprecationOfItsDeclarationThatNeverRuns(): void
    {
        $this->requireAliasesOfClient('PsalmTestDeprecatedLoopAliasLib', '
            if (false) {
                /** @deprecated */
                class OldClient extends Client {}
            }');

        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, '<?php
            function old(PsalmTestDeprecatedLoopAliasLib\Client $client): PsalmTestDeprecatedLoopAliasLib\OldClient {
                return $client;
            }');
        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            ['DeprecatedClass'],
            array_column(IssueBuffer::getIssuesDataForFile($file_path), 'type'),
        );
    }

    /**
     * Psalm's own process may hold an alias of the name, which the file of the project that the autoloader finds, and
     * has not run, declares as a class
     */
    public function testANameAFileTheAutoloaderHasNotRunDeclaresIsItsClass(): void
    {
        $other_path = $this->lib_dir . DIRECTORY_SEPARATOR . 'Other.php';
        file_put_contents($other_path, '<?php
            namespace PsalmTestUnrunAliasLib;
            class Other {}
            class_alias(Other::class, "PsalmTestUnrunAliasLib\Named");');
        /** @psalm-suppress UnresolvableInclude */
        require_once $other_path;

        $this->writeFileOf('PsalmTestUnrunAliasLib\Named', 'Named.php', '<?php
            namespace PsalmTestUnrunAliasLib;
            class Named {
                public function own(): int {
                    return 1;
                }
            }');

        $this->analyze('<?php
            function own(PsalmTestUnrunAliasLib\Named $named): int {
                return $named->own();
            }');
    }

    /**
     * realpath() gives no path for it
     */
    public function testAClassOfAnArchive(): void
    {
        $config = $this->project_analyzer->getConfig();
        assert($config instanceof TestConfig);
        $config->composer_files['Lib\Packed'] = 'phar://' . __DIR__ . '/fixtures/class_in_an_archive.tar/Packed.php';

        $this->analyze('<?php
            function get(Lib\Packed $packed): int {
                return $packed->get();
            }');
    }

    /**
     * Runs, as the autoloader does with the files it is given, a file of $namespace that gives the class `Client` the
     * name `OldClient` with class_alias() in a loop, and has the autoloader find it for that name
     */
    private function requireAliasesOfClient(string $namespace, string $declarations): void
    {
        $client_path = $this->writeFileOf($namespace . '\Client', 'Client.php', '<?php
            namespace ' . $namespace . ';
            class Client {
                public function get(): string {
                    return "a";
                }
            }');
        $aliases_path = $this->writeFileOf($namespace . '\OldClient', 'aliases.php', '<?php
            namespace ' . $namespace . ';
            foreach ([Client::class => "' . $namespace . '\OldClient"] as $class => $alias) {
                class_alias($class, $alias);
            }' . $declarations);

        /** @psalm-suppress UnresolvableInclude */
        require_once $client_path;
        /** @psalm-suppress UnresolvableInclude */
        require_once $aliases_path;
    }

    /** A file of the library the autoloader finds for the class-like $name */
    private function writeFileOf(string $name, string $file_name, string $contents): string
    {
        $path = $this->lib_dir . DIRECTORY_SEPARATOR . $file_name;
        file_put_contents($path, $contents);

        $config = $this->project_analyzer->getConfig();
        assert($config instanceof TestConfig);
        $config->composer_files[$name] = $path;

        return $path;
    }

    /** A file of the library the autoloader finds for the class-like `Lib\<name>` */
    private function writeLib(string $file_name, string $contents): void
    {
        $path = $this->lib_dir . DIRECTORY_SEPARATOR . $file_name;
        file_put_contents($path, $contents);

        $config = $this->project_analyzer->getConfig();
        assert($config instanceof TestConfig);
        $config->composer_files['Lib\\' . substr($file_name, 0, -4)] = $path;
    }

    private function analyze(string $code): void
    {
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $this->assertSame([], IssueBuffer::getIssuesData());
    }
}
