<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\IssueData;
use Psalm\IssueBuffer;

use function array_column;
use function array_map;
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
        $path = $this->loadLib('LoadedBase.php', '<?php
            namespace PsalmTestAliasLib;
            abstract class LoadedBase {
                protected int $n;
                public function __construct() {
                    $increment = function (int $i): int { return $i + 1; };
                    $this->n = $increment(1);
                }
            }
            class_alias(LoadedBase::class, "PsalmTestAliasLib\OldLoadedBase");');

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

    public function testAClassExtendsAnAliasTheAutoloaderLoadedWhereAConditionalAliasGivesTheRealNameToAMissingClass(): void
    {
        $this->loadLib('ReplacedBase.php', '<?php
            namespace PsalmTestAliasLib;
            class ReplacedBase {
                public function hello(): string { return "hi"; }
            }
            class_alias(ReplacedBase::class, "PsalmTestAliasLib\OldReplacedBase");');

        $this->analyze('<?php
            if (!class_exists("PsalmTestAliasLib\Legacy\ReplacedBase")) {
                class_alias("PsalmTestAliasLib\Legacy\ReplacedBase", "PsalmTestAliasLib\ReplacedBase");
            }
            final class Kid extends PsalmTestAliasLib\OldReplacedBase {}
            echo (new Kid())->hello();');
    }

    /**
     * The file of the child, which has the alias, is scanned before the file of the parent
     */
    public function testALoadedClassExtendsTheClassOfItsNameWhereAConditionalAliasGivesTheNameToAMissingClass(): void
    {
        $this->loadLib('ParentEvent.php', '<?php
            namespace PsalmTestAliasLib;
            class ParentEvent {
                public function stop(): void {}
            }');
        $this->loadLib('ActorEvent.php', '<?php
            namespace PsalmTestAliasLib;
            if (getenv("PSALM_TEST_LEGACY")) {
                class_alias("PsalmTestAliasLib\Legacy\ParentEvent", "PsalmTestAliasLib\ParentEvent");
            }
            class ActorEvent extends ParentEvent {}');

        $this->analyze('<?php
            function stop(PsalmTestAliasLib\ActorEvent $e): PsalmTestAliasLib\ParentEvent {
                $e->stop();
                return $e;
            }');
    }

    public function testALoadedInterfaceExtendsTheInterfaceOfItsNameWhereAConditionalAliasGivesTheNameToAMissingOne(): void
    {
        $this->loadLib('ParentStoppable.php', '<?php
            namespace PsalmTestAliasLib;
            interface ParentStoppable {
                public function stop(): void;
            }');
        $this->loadLib('ActorStoppable.php', '<?php
            namespace PsalmTestAliasLib;
            if (getenv("PSALM_TEST_LEGACY")) {
                class_alias("PsalmTestAliasLib\Legacy\ParentStoppable", "PsalmTestAliasLib\ParentStoppable");
            }
            interface ActorStoppable extends ParentStoppable {}');

        $this->analyze('<?php
            function stop(PsalmTestAliasLib\ActorStoppable $e): PsalmTestAliasLib\ParentStoppable {
                $e->stop();
                return $e;
            }');
    }

    public function testALoadedClassExtendsTheAliasOfANameDeclaredWhereItNeverRuns(): void
    {
        $this->loadLib('NeverDeclared.php', '<?php
            namespace PsalmTestAliasLib;
            class NewName {
                public function get(): string { return "new!"; }
            }
            class_alias(NewName::class, OldName::class);
            if (false) {
                class OldName {}
            }
            class KidOfOldName extends OldName {}');

        $this->analyze('<?php
            function get(PsalmTestAliasLib\KidOfOldName $kid): PsalmTestAliasLib\NewName {
                echo $kid->get();
                return $kid;
            }');
    }

    public function testATemplatedClassIsExtendedByTheAliasOfANameDeclaredWhereItNeverRuns(): void
    {
        $this->loadLib('NeverDeclaredBox.php', '<?php
            namespace PsalmTestAliasLib;
            /** @template T */
            class NewBox {
                /** @param T $value */
                public function __construct(public $value) {}
            }
            class_alias(NewBox::class, OldBox::class);
            if (false) {
                class OldBox {}
            }
            /** @extends NewBox<int> */
            class IntBox extends OldBox {}');

        $this->analyze('<?php
            function get(PsalmTestAliasLib\IntBox $box): int {
                return $box->value;
            }');
    }

    public function testATemplatedInterfaceIsExtendedByTheAliasOfANameDeclaredWhereItNeverRuns(): void
    {
        $this->loadLib('NeverDeclaredSource.php', '<?php
            namespace PsalmTestAliasLib;
            /** @template T */
            interface NewSource {
                /** @return T */
                public function get();
            }
            class_alias(NewSource::class, OldSource::class);
            if (false) {
                interface OldSource {}
            }
            /** @extends NewSource<int> */
            interface IntSource extends OldSource {}');

        $this->analyze('<?php
            function get(PsalmTestAliasLib\IntSource $source): int {
                return $source->get();
            }');
    }

    /**
     * No Composer autoloader maps the class-like, and its file does not parse in the analysed PHP version
     */
    #[DataProvider('providerClassLikesThatDoNotParse')]
    public function testALoadedClassLikeWhoseFileDoesNotParse(string $name, string $lib, string $code, string $error): void
    {
        $this->project_analyzer->setPhpVersion('7.4', 'tests');
        $this->loadLib($name . '.php', $lib);

        $this->expectException(CodeException::class);
        $this->expectExceptionMessage($error);

        $this->analyze($code);
    }

    /**
     * @return array<string, array{string, string, string, string}>
     * @psalm-pure
     */
    public static function providerClassLikesThatDoNotParse(): array
    {
        $method = 'public function f(int $i): int { return match (true) { $i > 1 => 2, default => 3 }; }';

        return [
            'class' => [
                'Php8Class',
                '<?php namespace PsalmTestAliasLib; class Php8Class { ' . $method . ' }',
                '<?php class Kid extends PsalmTestAliasLib\Php8Class {}',
                'UndefinedClass',
            ],
            'interface' => [
                'Php8Interface',
                '<?php namespace PsalmTestAliasLib; interface Php8Interface { const A = 1; }
                    function php8(int $i): int { return match (true) { $i > 1 => 2, default => 3 }; }',
                '<?php class Kid implements PsalmTestAliasLib\Php8Interface {}',
                'UndefinedClass',
            ],
            'trait' => [
                'Php8Trait',
                '<?php namespace PsalmTestAliasLib; trait Php8Trait { ' . $method . ' }',
                '<?php class Kid { use PsalmTestAliasLib\Php8Trait; }',
                'UndefinedTrait',
            ],
            'alias' => [
                'Php8Aliased',
                '<?php namespace PsalmTestAliasLib; class Php8Aliased { ' . $method . ' }
                    class_alias(Php8Aliased::class, "PsalmTestAliasLib\OldPhp8Aliased");',
                '<?php class Kid extends PsalmTestAliasLib\OldPhp8Aliased {}',
                'UndefinedClass',
            ],
        ];
    }

    public function testALoadedClassWhoseFileParses(): void
    {
        $this->project_analyzer->setPhpVersion('8.0', 'tests');
        $this->loadLib('ParsedClass.php', '<?php
            namespace PsalmTestAliasLib;
            class ParsedClass {
                public function f(int $i): int { return match (true) { $i > 1 => 2, default => 3 }; }
            }');

        $this->analyze('<?php
            final class Kid extends PsalmTestAliasLib\ParsedClass {}
            echo (new Kid())->f(1);');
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
        $aliases_path = $this->requireAliasesOfClient('PsalmTestDeprecatedLoopAliasLib', '
            if (false) {
                /** @deprecated */
                class OldClient extends Client {}
            }');
        // as a file of the "files" of the autoloader: scanned before the project, which records the declaration
        $this->project_analyzer->getCodebase()->scanAutoloadedFiles([$aliases_path => $aliases_path]);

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
     * The alias that the scan reads follows the analysed PHP version, while the one of the running process follows the
     * PHP that Psalm runs on
     */
    #[DataProvider('providerDeclarationsOfTheAliasedName')]
    public function testAnAliasThatDependsOnThePhpVersionFollowsTheAnalysedOne(string $namespace, string $declarations): void
    {
        $this->project_analyzer->setPhpVersion('7.4', 'tests');
        $aliases_path = $this->requireAliasOfCompatForEachPhpVersion($namespace, $declarations);
        $this->project_analyzer->getCodebase()->scanAutoloadedFiles([$aliases_path => $aliases_path]);

        $this->project_analyzer->getConfig()->throw_exception = false;
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, '<?php
            function seven(' . $namespace . '\\Compat $compat): int {
                return $compat->seven();
            }

            function eight(' . $namespace . '\\Compat $compat): void {
                $compat->eight();
            }');
        $this->analyzeFile($file_path, new Context());

        $this->assertSame(
            ['UndefinedMethod: Method ' . $namespace . '\\ForPhp7::eight does not exist'],
            array_map(
                static fn(IssueData $issue): string => $issue->type . ': ' . $issue->message,
                IssueBuffer::getIssuesDataForFile($file_path),
            ),
        );
    }

    /**
     * @return array<string, array{string, string}>
     * @psalm-pure
     */
    public static function providerDeclarationsOfTheAliasedName(): array
    {
        return [
            'no declaration' => ['PsalmTestVersionAliasLib', ''],
            'a declaration that never runs' => [
                'PsalmTestVersionAliasDeclaredLib',
                '
                if (false) {
                    class Compat {}
                }',
            ],
        ];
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
        $this->assertInstanceOf(TestConfig::class, $config);
        $config->composer_files['Lib\Packed'] = 'phar://' . __DIR__ . '/fixtures/class_in_an_archive.tar/Packed.php';

        $this->analyze('<?php
            function get(Lib\Packed $packed): int {
                return $packed->get();
            }');
    }

    /**
     * Runs, as the autoloader does with the files it is given, a file of $namespace that gives the class `Client` the
     * name `OldClient` with class_alias() in a loop, and has the autoloader find it for that name
     *
     * @return string the path of the file giving the aliases
     */
    private function requireAliasesOfClient(string $namespace, string $declarations): string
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

        return $aliases_path;
    }

    /**
     * Runs, as the autoloader does with the files it is given, a file of $namespace that gives the name `Compat` to
     * `ForPhp8` on PHP 8 and to `ForPhp7` before, and has the autoloader find it for that name
     *
     * @return string the path of the file giving the alias
     */
    private function requireAliasOfCompatForEachPhpVersion(string $namespace, string $declarations): string
    {
        $this->writeFileOf($namespace . '\\ForPhp7', 'ForPhp7.php', '<?php
            namespace ' . $namespace . ';
            class ForPhp7 {
                public function seven(): int {
                    return 7;
                }
            }');
        $php8_path = $this->writeFileOf($namespace . '\\ForPhp8', 'ForPhp8.php', '<?php
            namespace ' . $namespace . ';
            class ForPhp8 {
                public function eight(): int {
                    return 8;
                }
            }');
        $aliases_path = $this->writeFileOf($namespace . '\\Compat', 'compat.php', '<?php
            namespace ' . $namespace . ';
            if (\\PHP_VERSION_ID >= 80000) {
                \\class_alias(ForPhp8::class, "' . $namespace . '\\Compat");
            } else {
                \\class_alias(ForPhp7::class, "' . $namespace . '\\Compat");
            }' . $declarations);

        /** @psalm-suppress UnresolvableInclude */
        require_once $php8_path;
        /** @psalm-suppress UnresolvableInclude */
        require_once $aliases_path;

        return $aliases_path;
    }

    /** A file of the library the autoloader finds for the class-like $name */
    private function writeFileOf(string $name, string $file_name, string $contents): string
    {
        $path = $this->lib_dir . DIRECTORY_SEPARATOR . $file_name;
        file_put_contents($path, $contents);

        $config = $this->project_analyzer->getConfig();
        $this->assertInstanceOf(TestConfig::class, $config);
        $config->composer_files[$name] = $path;

        return $path;
    }

    /** A file of the library the autoloader finds for the class-like `Lib\<name>` */
    private function writeLib(string $file_name, string $contents): void
    {
        $path = $this->lib_dir . DIRECTORY_SEPARATOR . $file_name;
        file_put_contents($path, $contents);

        $config = $this->project_analyzer->getConfig();
        $this->assertInstanceOf(TestConfig::class, $config);
        $config->composer_files['Lib\\' . substr($file_name, 0, -4)] = $path;
    }

    /** A file of a library this process has loaded, and no Composer autoloader maps */
    private function loadLib(string $file_name, string $contents): string
    {
        $path = $this->lib_dir . DIRECTORY_SEPARATOR . $file_name;
        file_put_contents($path, $contents);
        /** @psalm-suppress UnresolvableInclude */
        require_once $path;

        return $path;
    }

    private function analyze(string $code): void
    {
        $file_path = (string) getcwd() . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'somefile.php';
        $this->addFile($file_path, $code);
        $this->analyzeFile($file_path, new Context());

        $this->assertSame([], IssueBuffer::getIssuesData());
    }
}
