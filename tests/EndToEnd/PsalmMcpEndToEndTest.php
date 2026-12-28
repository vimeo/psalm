<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use Amp\Ipc\Sync\ChannelException;
use Amp\Serialization\PassthroughSerializer;
use ArrayObject;
use FilesystemIterator;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Internal\Mcp\SharedSession;
use Psalm\Internal\Mcp\Worker;
use Psalm\Internal\VersionUtils;
use Psalm\Tests\Config\Plugin\FactsPlugin;
use Psalm\Tests\Config\Plugin\FileHooksPlugin;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Symfony\Component\Process\Process;

use function Amp\Ipc\connect;
use function array_unique;
use function basename;
use function count;
use function define;
use function defined;
use function dirname;
use function end;
use function exec;
use function extension_loaded;
use function fclose;
use function fgets;
use function file;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function fileperms;
use function fread;
use function fwrite;
use function getenv;
use function getmypid;
use function is_dir;
use function is_file;
use function is_resource;
use function json_decode;
use function json_encode;
use function mkdir;
use function posix_kill;
use function preg_match;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function realpath;
use function rmdir;
use function serialize;
use function sprintf;
use function str_contains;
use function str_repeat;
use function str_replace;
use function stream_select;
use function stream_set_blocking;
use function strlen;
use function strrpos;
use function strtr;
use function substr;
use function substr_count;
use function sys_get_temp_dir;
use function time;
use function touch;
use function trim;
use function uniqid;
use function unlink;
use function usleep;

use const DIRECTORY_SEPARATOR;
use const FILE_IGNORE_NEW_LINES;
use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;
use const PHP_OS_FAMILY;

/**
 * Runs psalm-mcp in a copy of the DummyProjectWithErrors fixture and talks to it as an MCP client
 */
final class PsalmMcpEndToEndTest extends PsalmEndToEndTestCase
{
    private const GREETER = <<<'PHP'
    <?php
    namespace Acme\SampleProject;

    final class Greeter
    {
        public function name(?User $user): string
        {
            return $user->getName();
        }
    }

    final class User
    {
        public function getName(): string
        {
            return 'a';
        }
    }

    PHP;

    /** @var resource|null */
    private $process = null;

    /** @var resource|closed-resource|null */
    private $stdin = null;

    /** @var array{1?: resource} */
    private array $pipes = [];

    private string $stderr = '';

    private int $id = 0;

    /**
     * The files of the dependencies get an older time: the server loads the project again if one of them was written in
     * the second it started
     */
    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::$tmpDir . '/vendor', FilesystemIterator::SKIP_DOTS),
        ) as $file) {
            touch($file->getPathname(), time() - 60);
        }
    }

    #[Override]
    public function tearDown(): void
    {
        if (is_resource($this->stdin)) {
            fclose($this->stdin);
        }

        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }

        $this->process = null;
        $this->stdin = null;
        @unlink($this->stderr);

        parent::tearDown();
    }

    public function testTheToolsAreListed(): void
    {
        $this->initPsalm();
        $this->startServer();

        $result = $this->request('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => [],
            'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]);
        $this->assertSame('2025-06-18', self::at($result, 'protocolVersion'));
        $this->assertSame('psalm', self::at($result, 'serverInfo', 'name'));

        $this->notify('notifications/initialized');

        $tools = $this->request('tools/list');
        $this->assertSame('psalm_check', self::at($tools, 'tools', 0, 'name'));
        $this->assertSame('psalm_explain', self::at($tools, 'tools', 11, 'name'));
    }

    public function testAFileIsCheckedAgainAfterItChangesOnDisk(): void
    {
        $this->initPsalm();
        $this->startServer();

        $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
        $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);
        $this->assertStringContainsString('InvalidReturnStatement', $output);

        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = (string) file_get_contents($file);
        file_put_contents($file, str_replace("return 'bar';", 'return 12345;', $contents));

        $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
        $this->assertStringContainsString('No issues found in 1 file.', $output);

        // Windows has no change time, so there the modification time has to be recent
        if (PHP_OS_FAMILY === 'Windows') {
            return;
        }

        // the same size and modification time, so that only the contents tell that the file changed
        $mtime = (int) filemtime($file);
        file_put_contents($file, str_replace("return 'bar';", "return 'baz';", $contents));
        touch($file, $mtime);

        $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
        $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);
    }

    public function testAFileAddedAfterTheStartIsChecked(): void
    {
        $this->initPsalm();
        $this->startServer();

        $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);

        file_put_contents(self::$tmpDir . '/src/Greeter.php', self::GREETER);

        $output = $this->callTool('psalm_check', ['paths' => ['src']]);
        $this->assertStringContainsString('PossiblyNullReference - src/Greeter.php:8:23', $output);
        $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php', $output);
    }

    public function testAChangedConfigIsLoadedAgain(): void
    {
        $this->initPsalm();
        $this->startServer();

        $output = $this->callTool('psalm_check', ['paths' => ['src']]);
        $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);

        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace('</projectFiles>', '</projectFiles><issueHandlers>'
            . '<InvalidReturnType errorLevel="suppress"/><InvalidReturnStatement errorLevel="suppress"/>'
            . '</issueHandlers>', $config));

        $output = $this->callTool('psalm_check', ['paths' => ['src']]);
        $this->assertStringContainsString('No issues found in 1 file.', $output);
    }

    public function testAStubReplacesWhatItsClassInherits(): void
    {
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace('</projectFiles>', '</projectFiles>'
            . '<extraFiles><directory name="library"/></extraFiles><stubs><file name="library.phpstub"/></stubs>', $config));
        mkdir(self::$tmpDir . '/library');
        file_put_contents(self::$tmpDir . '/library/Child.php', <<<'PHP'
            <?php
            namespace Library;
            class Base { public const FORMAT = 'xml'; }
            class Child extends Base {}
            PHP);
        file_put_contents(self::$tmpDir . '/library.phpstub', <<<'PHP'
            <?php
            namespace Library;
            class Child { public const FORMAT = 'json'; }
            PHP);
        file_put_contents(self::$tmpDir . '/src/format.php', <<<'PHP'
            <?php
            namespace Acme\SampleProject;
            /** @return 'json' */
            function format(): string { return \Library\Child::FORMAT; }
            PHP);

        try {
            $this->startServer();
            $output = $this->callTool('psalm_check', ['paths' => ['src/format.php']]);
        } finally {
            unlink(self::$tmpDir . '/library/Child.php');
            rmdir(self::$tmpDir . '/library');
            unlink(self::$tmpDir . '/library.phpstub');
        }

        $this->assertStringContainsString('No issues found in 1 file.', $output);
    }

    public function testAChangedFileThatAPluginReadsIsLoadedAgain(): void
    {
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        $plugins = '<plugins>' . FactsPlugin::DECLARATION . '</plugins></psalm>';
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace('</psalm>', $plugins, $config));
        file_put_contents(self::$tmpDir . '/src/Old.php', "<?php\nnamespace Acme\\SampleProject;\nfinal class Old {}\n");
        file_put_contents(self::$tmpDir . '/src/UsesOld.php', "<?php\nnamespace Acme\\SampleProject;\nnew Old();\n");
        mkdir(self::$tmpDir . '/facts');
        $check = ['paths' => ['src/UsesOld.php']];

        try {
            $this->startServer();
            $this->assertStringContainsString('No issues found', $this->callTool('psalm_check', $check));

            file_put_contents(self::$tmpDir . '/facts/deprecated.txt', 'Acme\SampleProject\Old');
            $this->assertStringContainsString('DeprecatedClass', $this->callTool('psalm_check', $check));
        } finally {
            @unlink(self::$tmpDir . '/facts/deprecated.txt');
            rmdir(self::$tmpDir . '/facts');
        }
    }

    public function testAChangedBaselineIsLoadedAgain(): void
    {
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm errorBaseline="psalm-baseline.xml"', $config),
        );
        $baseline = self::$tmpDir . '/psalm-baseline.xml';
        file_put_contents($baseline, '<?xml version="1.0" encoding="UTF-8"?><files/>');
        $this->startServer();

        $output = $this->callTool('psalm_check', ['paths' => ['src']]);
        $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);

        file_put_contents($baseline, '<?xml version="1.0" encoding="UTF-8"?><files><file src="src/FileWithErrors.php">'
            . '<InvalidReturnType><code><![CDATA[int]]></code></InvalidReturnType></file></files>');

        $output = $this->callTool('psalm_check', ['paths' => ['src']]);
        $this->assertStringNotContainsString('InvalidReturnType', $output);
        $this->assertStringContainsString('InvalidReturnStatement', $output);
    }

    public function testAChangedDependencyIsLoadedAgain(): void
    {
        $this->initPsalm();
        file_put_contents(self::$tmpDir . '/src/UsesThing.php', <<<'PHP'
        <?php
        namespace Acme\SampleProject;

        final class UsesThing
        {
            public function go(): int
            {
                return (new \Acme\Lib\Thing())->go();
            }
        }

        PHP);

        $composer_json = (string) file_get_contents(self::$tmpDir . '/composer.json');
        $thing = self::$tmpDir . '/lib/Thing.php';
        $contents = "<?php\nnamespace Acme\\Lib;\nfinal class Thing { public function go(): int { return 1; } }\n";

        try {
            $this->startServer();

            $output = $this->callTool('psalm_check', ['paths' => ['src/UsesThing.php']]);
            $this->assertStringContainsString('UndefinedClass - src/UsesThing.php:8:', $output);

            mkdir(dirname($thing));
            file_put_contents($thing, $contents);
            file_put_contents(self::$tmpDir . '/composer.json', str_replace(
                '"psr-4": {',
                '"psr-4": {"Acme\\\\Lib\\\\": "lib/",',
                $composer_json,
            ));
            $this->dumpAutoload();

            $output = $this->callTool('psalm_check', ['paths' => ['src/UsesThing.php']]);
            $this->assertStringContainsString('No issues found in 1 file.', $output);

            // outside <projectFiles>
            file_put_contents($thing, str_replace(['int', '1'], ['string', '"a"'], $contents));

            $output = $this->callTool('psalm_check', ['paths' => ['src/UsesThing.php']]);
            $this->assertStringContainsString('InvalidReturnStatement - src/UsesThing.php:8:', $output);
        } finally {
            @unlink($thing);
            @rmdir(dirname($thing));
            file_put_contents(self::$tmpDir . '/composer.json', $composer_json);
            $this->dumpAutoload();
        }
    }

    public function testAMissingClassCreatedOutsideProjectFilesIsLoaded(): void
    {
        $this->initPsalm();
        file_put_contents(self::$tmpDir . '/src/UsesThing.php', <<<'PHP'
        <?php
        namespace Acme\SampleProject;

        final class UsesThing
        {
            public function go(): int
            {
                return (new \Acme\Lib\Thing())->go();
            }
        }

        PHP);

        $composer_json = (string) file_get_contents(self::$tmpDir . '/composer.json');
        $thing = self::$tmpDir . '/lib/Thing.php';
        $contents = "<?php\nnamespace Acme\\Lib;\nfinal class Thing { public function go(): int { return 1; } }\n";

        try {
            mkdir(dirname($thing));
            file_put_contents(self::$tmpDir . '/composer.json', str_replace(
                '"psr-4": {',
                '"psr-4": {"Acme\\\\Lib\\\\": "lib/",',
                $composer_json,
            ));
            $this->dumpAutoload();

            $this->startServer();

            $output = $this->callTool('psalm_check', ['paths' => ['src/UsesThing.php']]);
            $this->assertStringContainsString('UndefinedClass - src/UsesThing.php:8:', $output);

            // created outside <projectFiles>, without regenerating the Composer autoloader
            file_put_contents($thing, $contents);

            $output = $this->callTool('psalm_check', ['paths' => ['src/UsesThing.php']]);
            $this->assertStringContainsString('No issues found in 1 file.', $output);
        } finally {
            @unlink($thing);
            @rmdir(dirname($thing));
            file_put_contents(self::$tmpDir . '/composer.json', $composer_json);
            $this->dumpAutoload();
        }
    }

    public function testAMissingClassCreatedInsideProjectFilesDoesNotRestartWorker(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Needs pgrep');
        }

        $this->initPsalm();
        file_put_contents(
            self::$tmpDir . '/src/UsesThing.php',
            "<?php\nnamespace Acme\\SampleProject;\nfunction useThing(): int { return (new Thing())->go(); }\n",
        );

        $thing = self::$tmpDir . '/src/Thing.php';

        try {
            $this->startServer();

            $output = $this->callTool('psalm_check', ['paths' => ['src/UsesThing.php']]);
            $this->assertStringContainsString('UndefinedClass - src/UsesThing.php:3:', $output);

            $pids_before = $this->workerPids();
            $this->assertCount(1, $pids_before);

            file_put_contents(
                $thing,
                "<?php\nnamespace Acme\\SampleProject;\nfinal class Thing { public function go(): int { return 1; } }\n",
            );

            $output = $this->callTool('psalm_check', ['paths' => ['src/UsesThing.php']]);
            $this->assertStringContainsString('No issues found in 1 file.', $output);
            $this->assertSame($pids_before, $this->workerPids());
        } finally {
            @unlink($thing);
        }
    }

    public function testAnInvalidConfigIsReportedUntilItIsFixed(): void
    {
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace('name="src"', 'name="missing"', $config));
        $this->startServer();

        $this->request('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => []]);

        $result = $this->request('tools/call', ['name' => 'psalm_check', 'arguments' => ['paths' => ['src']]]);
        $this->assertTrue(self::at($result, 'isError'));
        $this->assertStringContainsString(
            'Could not resolve config path to',
            self::string($result, 'content', 0, 'text'),
        );

        file_put_contents(self::$tmpDir . '/psalm.xml', $config);

        $output = $this->callTool('psalm_check', ['paths' => ['src']]);
        $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);
    }

    public function testTheTypeAndTheSymbolAtAPositionAreShown(): void
    {
        file_put_contents(self::$tmpDir . '/src/Greeter.php', self::GREETER);
        $this->initPsalm();
        $this->startServer();

        $output = $this->callTool('psalm_inspect', ['file' => 'src/Greeter.php', 'line' => 8, 'text' => 'getName']);
        $this->assertStringContainsString('`getName()` at 8:23' . "\n" . '  type: string', $output);
        $this->assertStringContainsString(
            'symbol: Acme\SampleProject\User::getName, declared at src/Greeter.php:14:21',
            $output,
        );

        $output = $this->callTool('psalm_inspect', ['file' => 'src/Greeter.php', 'line' => 8, 'column' => 16]);
        $this->assertStringContainsString('`$user` at 8:16' . "\n" . '  type: Acme\SampleProject\User|null', $output);

        // a declaration
        $output = $this->callTool('psalm_inspect', ['file' => 'src/Greeter.php', 'line' => 14, 'text' => 'getName']);
        $this->assertStringContainsString(
            "`getName` at 14:21\n  symbol: Acme\\SampleProject\\User::getName, declared at src/Greeter.php:14:21",
            $output,
        );
    }

    public function testTheReferencesToASymbolAreListed(): void
    {
        file_put_contents(self::$tmpDir . '/src/Greeter.php', self::GREETER);
        $this->initPsalm();
        $this->startServer();

        $output = $this->callTool('psalm_references', ['symbol' => 'Acme\SampleProject\User::getName']);
        $this->assertStringContainsString('1 reference to Acme\SampleProject\User::getName:', $output);
        $this->assertStringContainsString('src/Greeter.php:8:23 return $user->getName();', $output);

        file_put_contents(
            self::$tmpDir . '/src/Greeter.php',
            str_replace('return $user->getName();', 'return "";', self::GREETER),
        );

        $output = $this->callTool('psalm_references', ['file' => 'src/Greeter.php', 'line' => 14, 'text' => 'getName']);
        $this->assertStringContainsString('No references to Acme\SampleProject\User::getName found.', $output);
    }

    private const SHAPES = <<<'PHP'
    <?php
    namespace Acme\SampleProject;

    interface Shape
    {
        public function area(): int;
    }

    /**
     * @template T
     * @method T last()
     * @property-read T $top
     */
    abstract class Collection implements Shape
    {
        /** @var list<T> */
        protected array $items = [];

        /** @return T|null */
        public function first(int $skip = 0): mixed
        {
            return $this->items[$skip] ?? null;
        }

        public function area(): int
        {
            return 1;
        }

        private function hidden(): void
        {
        }
    }

    /** @extends Collection<User> */
    final class Users extends Collection
    {
        public const LIMIT = 5;

        public function area(): int
        {
            return 2;
        }
    }

    enum Suit: string
    {
        case Hearts = 'h';
    }

    function show(Users $users): int
    {
        return $users->area();
    }

    PHP;

    private function writeShapes(): void
    {
        file_put_contents(self::$tmpDir . '/src/Shapes.php', self::SHAPES);
        file_put_contents(self::$tmpDir . '/src/Greeter.php', self::GREETER);
        $this->initPsalm();
        $this->startServer([__DIR__ . '/../../psalm-mcp', '--php-version=8.3']);
    }

    public function testTheSymbolsAreFoundByAPartOfTheirName(): void
    {
        $this->writeShapes();
        $namespace = 'Acme\SampleProject\\';

        $this->assertStringStartsWith(
            $namespace . 'Users (class, src/Shapes.php:',
            $this->callTool('psalm_symbols', ['query' => 'users']),
        );
        $this->assertStringStartsWith(
            $namespace . "User (class, src/Greeter.php:12)\n" . $namespace . 'Users (class, src/Shapes.php:',
            $this->callTool('psalm_symbols', ['query' => 'user']),
        );
        $this->assertSame(
            $namespace . 'Collection::first (method, src/Shapes.php:20)',
            $this->callTool('psalm_symbols', ['query' => 'collection::fir']),
        );
        $this->assertSame(
            $namespace . 'Suit::Hearts (case, src/Shapes.php:48)',
            $this->callTool('psalm_symbols', ['query' => 'hearts']),
        );
        $this->assertStringContainsString(
            $namespace . 'show (function, src/Shapes.php:51)',
            $this->callTool('psalm_symbols', ['query' => '\\acme\\sampleproject\\show']),
        );
        $this->assertStringContainsString(
            'Nothing named like `nowhere` found',
            $this->callTool('psalm_symbols', ['query' => 'nowhere']),
        );

        // a file changed on disk
        file_put_contents(self::$tmpDir . '/src/Greeter.php', str_replace('User', 'Nowhere', self::GREETER));
        $this->assertSame(
            $namespace . 'Nowhere (class, src/Greeter.php:12)',
            $this->callTool('psalm_symbols', ['query' => 'nowhere']),
        );
    }

    public function testTheMembersOfATypeAreListedWithItsTypeArguments(): void
    {
        $this->writeShapes();
        $expected = <<<'TEXT'
        Acme\SampleProject\Users (final class, src/Shapes.php:36) extends Acme\SampleProject\Collection implements Acme\SampleProject\Shape

        Constants:
        public const LIMIT: 5

        Properties:
        protected list<Acme\SampleProject\User> $items  // Acme\SampleProject\Collection
        @property-read Acme\SampleProject\User $top

        Methods:
        final public function area(): int  // line 40
        public function first(int $skip = 0): Acme\SampleProject\User|null  // Acme\SampleProject\Collection
        @method public function last(): Acme\SampleProject\User
        TEXT;

        $this->assertSame($expected, $this->callTool('psalm_members', ['type' => 'Acme\SampleProject\Users']));
        $this->assertSame($expected, $this->callTool(
            'psalm_members',
            ['file' => 'src/Shapes.php', 'line' => 53, 'text' => '$users'],
        ));
        $this->assertStringEndsWith(
            "Methods:\npublic function first(int \$skip = 0): int|null  // line 20",
            $this->callTool('psalm_members', ['type' => 'Acme\SampleProject\Collection<int>', 'name' => 'first']),
        );
        $this->assertStringContainsString(
            "Constants:\ncase Hearts",
            $this->callTool('psalm_members', ['type' => 'Acme\SampleProject\Suit']),
        );
        $this->assertStringContainsString(
            'it is not the type of an object',
            $this->callFailingTool('psalm_members', ['type' => 'int']),
        );
        $this->assertStringContainsString(
            'is not a class that the project declares or uses',
            $this->callFailingTool('psalm_members', ['type' => 'Nope']),
        );
    }

    public function testTheMembersOfATemplateAndOfAnEnumCaseAreThoseOfItsBoundAndOfTheEnum(): void
    {
        file_put_contents(self::$tmpDir . '/src/Printer.php', <<<'PHP'
            <?php
            namespace Acme\SampleProject;

            /** @template T of User */
            final class Printer
            {
                /** @param T $user */
                public function print(User $user): string
                {
                    return $user->getName();
                }
            }

            function suit(Suit $suit): string
            {
                return $suit === Suit::Hearts ? $suit->value : '';
            }

            enum Saison
            {
                case Été;
                case Hiver;
            }
            PHP);
        $this->writeShapes();
        $namespace = 'Acme\SampleProject\\';

        $this->assertStringContainsString(
            'public function getName(): string',
            $this->callTool('psalm_members', ['file' => 'src/Printer.php', 'line' => 10, 'text' => '$user']),
        );
        $this->assertStringContainsString(
            "Constants:\ncase Hearts",
            $this->callTool('psalm_members', ['file' => 'src/Printer.php', 'line' => 16, 'text' => '$suit->']),
        );

        // the types that psalm_inspect shows
        $this->assertStringContainsString(
            'public function getName(): string',
            $this->callTool('psalm_members', ['type' => "Té:{$namespace}Printer as {$namespace}User|null"]),
        );
        $this->assertStringContainsString(
            "Constants:\ncase Été",
            $this->callTool('psalm_members', ['type' => "enum({$namespace}Saison::Été)"]),
        );
    }

    public function testTheMembersOfAClassWhoseParentIsMissingAreListed(): void
    {
        file_put_contents(
            self::$tmpDir . '/src/Orphan.php',
            "<?php\nnamespace Acme\\SampleProject;\n\n/** @method int magic() */\n"
                . "final class Orphan extends \\Missing\\Base\n{\n    public function own(): void {}\n}\n",
        );
        $this->initPsalm();
        $this->startServer();

        $output = $this->callTool('psalm_members', ['type' => 'Acme\SampleProject\Orphan']);
        $this->assertStringContainsString('extends Missing\Base', $output);
        $this->assertStringContainsString('public function own(): void', $output);
        $this->assertStringContainsString('@method final public function magic(): int', $output);
    }

    public function testTheImplementationsAndOverridesAreListed(): void
    {
        $this->writeShapes();
        $namespace = 'Acme\SampleProject\\';

        $this->assertSame(
            '2 classes extend, implement or use ' . $namespace . "Shape:\n"
                . $namespace . "Collection (abstract class, implements it, src/Shapes.php:14)\n"
                . $namespace . 'Users (class, implements it, src/Shapes.php:36)',
            $this->callTool('psalm_implementations', ['symbol' => 'Acme\SampleProject\Shape']),
        );
        $this->assertSame(
            '1 method overrides or implements ' . $namespace . "Collection::area (class, src/Shapes.php:25):\n"
                . $namespace . "Users::area (class, src/Shapes.php:40)\n\nIt overrides or implements:\n"
                . $namespace . 'Shape::area (interface, src/Shapes.php:6)',
            $this->callTool(
                'psalm_implementations',
                ['file' => 'src/Shapes.php', 'line' => 25, 'text' => 'area'],
            ),
        );
        $this->assertStringContainsString(
            'has no method `nope`',
            $this->callFailingTool('psalm_implementations', ['symbol' => 'Acme\SampleProject\Users::nope']),
        );
    }

    public function testTheStepsOfTaintIssuesAreShown(): void
    {
        file_put_contents(
            self::$tmpDir . '/src/Tainted.php',
            "<?php\n\$name = (string) \$_GET['name'];\n\necho \$name;\n",
        );
        $this->initPsalm();
        $this->startServer();

        $output = $this->callTool('psalm_trace', ['file' => 'src/Tainted.php', 'types' => ['TaintedHtml']]);
        $this->assertStringContainsString('TaintedHtml - src/Tainted.php:4:1 - ', $output);
        $this->assertStringContainsString("  1. \$_GET at src/Tainted.php:2:18\n", $output);
        $this->assertStringContainsString('call to echo at src/Tainted.php:4:6', $output);
        $this->assertStringEndsWith("\n1 taint issue.", $output);

        $this->assertSame(
            'No taint issue found there.',
            $this->callTool('psalm_trace', ['file' => 'src/Tainted.php', 'line' => 2]),
        );
    }

    public function testTheStepsOfTheTaintIssuesInTheBaselineAreShown(): void
    {
        file_put_contents(self::$tmpDir . '/src/Tainted.php', "<?php\necho (string) \$_GET['name'];\n");
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            ['runTaintAnalysis="false"', '<psalm'],
            ['runTaintAnalysis="true"', '<psalm errorBaseline="psalm-baseline.xml"'],
            $config,
        ));
        file_put_contents(
            self::$tmpDir . '/psalm-baseline.xml',
            '<?xml version="1.0" encoding="UTF-8"?><files><file src="src/Tainted.php">'
                . '<TaintedHtml><code><![CDATA[echo (string) $_GET[\'name\'];]]></code></TaintedHtml></file></files>',
        );
        $this->startServer();

        $this->assertStringNotContainsString('TaintedHtml - src/Tainted.php', $this->callTool('psalm_check', []));

        $output = $this->callTool('psalm_trace', ['file' => 'src/Tainted.php']);
        $this->assertStringContainsString('TaintedHtml - src/Tainted.php:2:', $output);

        // the trace shows them, but they stay in the baseline
        $output = $this->callTool('psalm_check', ['types' => ['TaintedHtml']]);
        $this->assertStringNotContainsString('TaintedHtml - src/Tainted.php', $output);
    }

    public function testTheFixesAreShownAndWritten(): void
    {
        $file = self::$tmpDir . '/src/Fixed.php';
        $code = "<?php\nfinal class Fixed\n{\n    public function one()\n    {\n        return 1;\n    }\n}\n";
        file_put_contents($file, $code);
        $this->initPsalm();
        $this->startServer();
        $arguments = ['types' => ['MissingReturnType'], 'paths' => ['src/Fixed.php']];

        $output = $this->callTool('psalm_fix', $arguments);
        $this->assertStringContainsString("-    public function one()\n+    public function one(): int", $output);
        $this->assertStringContainsString('Nothing is written yet.', $output);
        $this->assertStringEqualsFile($file, $code);

        $output = $this->callTool('psalm_apply', ['change' => '1']);
        $this->assertStringContainsString('The files are written.', $output);
        $this->assertStringEqualsFile($file, str_replace('one()', 'one(): int', $code));

        $this->assertStringContainsString('There is nothing to change.', $this->callTool('psalm_fix', $arguments));
        $this->assertStringContainsString(
            'No issues found in 1 file.',
            $this->callTool('psalm_check', ['paths' => ['src/Fixed.php'], 'types' => ['MissingReturnType']]),
        );

        // a directory that also has files outside the project
        file_put_contents($file, $code);
        $outside = self::$tmpDir . '/Outside.php';
        file_put_contents($outside, str_replace('Fixed', 'Outside', $code));
        $output = $this->callTool('psalm_fix', ['types' => ['MissingReturnType'], 'paths' => ['.']]);
        unlink($outside);
        $this->assertStringContainsString('src/Fixed.php', $output);
        $this->assertStringNotContainsString('Outside', $output);

        $this->assertStringContainsString(
            'is not one of the files that psalm.xml includes',
            $this->callFailingTool(
                'psalm_fix',
                ['types' => ['MissingReturnType'], 'paths' => ['vendor/autoload.php']],
            ),
        );
        $this->assertStringContainsString(
            'MissingReturnType',
            $this->callFailingTool('psalm_fix', ['types' => ['--config=other.xml']]),
        );
    }

    public function testARenameIsShownAndWritten(): void
    {
        $this->writeShapes();
        $file = self::$tmpDir . '/src/Shapes.php';
        $arguments = ['symbol' => 'Acme\SampleProject\Users::area', 'to' => 'size'];

        // before the rename, so that the server has to load the changed file again
        $this->callTool('psalm_check', ['paths' => ['src/Shapes.php']]);

        $output = $this->callTool('psalm_rename', $arguments);
        $this->assertStringContainsString("-    return \$users->area();\n+    return \$users->size();", $output);
        $this->assertStringContainsString('Nothing is written yet.', $output);
        $this->assertStringEqualsFile($file, self::SHAPES);

        // only what was previewed, and only once
        file_put_contents($file, str_replace('return 1;', 'return 3;', self::SHAPES));
        $output = $this->callFailingTool('psalm_apply', ['change' => '2']);
        $this->assertStringContainsString('There is no change "2"', $output);
        file_put_contents($file, str_replace('$users->area()', '$users->area() + 1', self::SHAPES));
        $output = $this->callFailingTool('psalm_apply', ['change' => '1']);
        $this->assertStringContainsString('The files have changed since the preview', $output);
        file_put_contents($file, self::SHAPES);
        $output = $this->callFailingTool('psalm_apply', ['change' => '1']);
        $this->assertStringContainsString('There is no change "1"', $output);

        $this->assertStringContainsString('`change`: "2".', $this->callTool('psalm_rename', $arguments));
        $output = $this->callTool('psalm_apply', ['change' => '2']);
        $this->assertStringContainsString('The files are written.', $output);
        $this->assertStringEqualsFile($file, str_replace('area', 'size', self::SHAPES));
        $this->assertStringContainsString(
            'final public function size(): int',
            $this->callTool('psalm_members', ['type' => 'Acme\SampleProject\Users']),
        );

        foreach (['--config=other.xml', 'a b', 'A::b::c', 'A,B', ''] as $symbol) {
            $this->assertStringContainsString(
                '`symbol` must have names such as',
                $this->callFailingTool('psalm_rename', ['symbol' => $symbol, 'to' => 'x']),
            );
        }
        $this->assertStringContainsString(
            'Psalm failed (exit code 1)',
            $this->callFailingTool('psalm_rename', ['symbol' => 'Nope::x', 'to' => 'y']),
        );
    }

    public function testAMoveIsShownAndWritten(): void
    {
        $this->writeShapes();
        $file = self::$tmpDir . '/src/Greeter.php';
        $moved = self::$tmpDir . '/src/Model/User.php';
        $arguments = ['symbols' => ['Acme\SampleProject\User'], 'into' => 'Acme\SampleProject\Model'];

        $output = $this->callTool('psalm_move', $arguments);
        $this->assertStringContainsString('+    public function name(?Model\User $user): string', $output);
        $this->assertStringContainsString('Nothing is written yet.', $output);
        $this->assertStringEqualsFile($file, self::GREETER);
        $this->assertFileDoesNotExist($moved);

        $output = $this->callTool('psalm_apply', ['change' => '1']);
        $this->assertStringContainsString('The files are written.', $output);
        $this->assertStringContainsString('?Model\User $user', (string) file_get_contents($moved));
        $this->assertFileDoesNotExist($file);
        unlink($moved);
        rmdir(dirname($moved));

        $this->assertStringContainsString(
            '`symbols` is required',
            $this->callFailingTool('psalm_move', ['symbols' => [], 'into' => 'A']),
        );
    }

    public function testAClassThatIsDeletedIsUndefined(): void
    {
        $this->initPsalm();
        $user = self::$tmpDir . '/src/User.php';
        file_put_contents($user, "<?php\nnamespace Acme\\SampleProject;\nfinal class User {}\n");
        file_put_contents(
            self::$tmpDir . '/src/UsesUser.php',
            "<?php\nnamespace Acme\\SampleProject;\nfunction same(User \$user): User { return \$user; }\n",
        );
        $this->startServer();

        $output = $this->callTool('psalm_check', ['paths' => ['src/UsesUser.php']]);
        $this->assertStringContainsString('No issues found in 1 file.', $output);

        unlink($user);

        $output = $this->callTool('psalm_check', ['paths' => ['src/UsesUser.php']]);
        $this->assertStringContainsString('UndefinedClass - src/UsesUser.php:3:15', $output);
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerThreads(): iterable
    {
        yield 'one thread' => ['--threads=1'];
        yield 'several threads' => ['--threads=2'];
    }

    #[DataProvider('providerThreads')]
    public function testTheReferencesOfAClassAreListedAgainAfterAChange(string $threads): void
    {
        for ($i = 0; $i < 10; $i++) {
            file_put_contents(
                self::$tmpDir . "/src/Import$i.php",
                "<?php\nnamespace Acme\\Importer;\nuse Acme\\SampleProject\\User;\n"
                    . "function import$i(User \$user): string { return \$user->getName(); }\n",
            );
        }
        file_put_contents(self::$tmpDir . '/src/Greeter.php', self::GREETER);
        $this->initPsalm();
        $this->startServer([__DIR__ . '/../../psalm-mcp', $threads]);

        $output = $this->callTool('psalm_references', ['symbol' => 'Acme\SampleProject\User']);
        $this->assertStringContainsString('32 references to Acme\SampleProject\User:', $output);
        for ($i = 0; $i < 10; $i++) {
            $this->assertStringContainsString("src/Import$i.php:3:5 use Acme\\SampleProject\\User;", $output);
            $this->assertStringContainsString("src/Import$i.php:4:18 ", $output);
        }

        // an import that is gone isn't listed
        file_put_contents(self::$tmpDir . '/src/Import3.php', "<?php\nnamespace Acme\\Importer;\n");
        $output = $this->callTool('psalm_references', ['symbol' => 'Acme\SampleProject\User']);
        $this->assertStringContainsString('29 references to Acme\SampleProject\User:', $output);
        $this->assertStringNotContainsString('src/Import3.php', $output);
    }

    public function testTheCodebaseOfARunningLanguageServerIsUsed(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        file_put_contents(self::$tmpDir . '/src/Greeter.php', self::GREETER);
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = (string) file_get_contents($file);
        [$language_server, $pipes] = $this->startLanguageServer($file, str_replace("return 'bar';", 'return 12345;', $contents));

        try {
            $this->startServer();

            // the text on disk, not the unsaved one of the editor
            $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
            $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);

            // also if the editor wasn't told of the change
            file_put_contents($file, str_replace("return 'bar';", 'return 1;', $contents));
            $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
            $this->assertStringContainsString('No issues found in 1 file.', $output);
            file_put_contents($file, str_replace("return 'bar';", "return 'baz';", $contents));
            $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
            $this->assertStringContainsString("inferred type ''baz''", $output);

            // in a file that the editor has analysed with another text
            file_put_contents($file, str_replace("return 'bar';", "\$_s = 'baz'; return \$_s;", $contents));
            $output = $this->callTool('psalm_inspect', [
                'file' => 'src/FileWithErrors.php',
                'line' => 7,
                'text' => '$_s',
            ]);
            $this->assertStringContainsString("type: 'baz'", $output);

            // the editor keeps its own text
            $this->sendToLanguageServer($pipes[0], ['id' => 2, 'method' => 'textDocument/hover', 'params' => [
                'textDocument' => ['uri' => 'file://' . (string) realpath($file)],
                'position' => ['line' => 5, 'character' => 12],
            ]]);
            $output = $this->readFromLanguageServer($pipes[1], '"id":2');
            $this->assertStringNotContainsString('publishDiagnostics', $output);

            $output = $this->callTool('psalm_inspect', ['file' => 'src/Greeter.php', 'line' => 8, 'text' => 'getName']);
            $this->assertStringContainsString('type: string', $output);

            // a file that the editor doesn't have open
            file_put_contents(self::$tmpDir . '/src/Greeter.php', str_replace('?User', 'User', self::GREETER));
            $output = $this->callTool('psalm_check', ['paths' => ['src/Greeter.php']]);
            $this->assertStringContainsString('No issues found in 1 file.', $output);

            $this->assertStringContainsString(
                'public function getName(): string',
                $this->callTool('psalm_members', ['type' => 'Acme\SampleProject\User']),
            );
            $this->assertStringContainsString(
                'User::getName (method, src/Greeter.php:14)',
                $this->callTool('psalm_symbols', ['query' => 'getname']),
            );
            $this->assertStringContainsString(
                'Nothing extends, implements or uses',
                $this->callTool('psalm_implementations', ['symbol' => 'Acme\SampleProject\User']),
            );
            $this->assertStringContainsString(
                'There is nothing to change.',
                $this->callTool('psalm_fix', ['types' => ['RedundantCast'], 'paths' => ['src/Greeter.php']]),
            );

            $this->assertSame(0, $this->countWorkers());

            // in a process of its own
            $output = $this->callTool('psalm_references', ['symbol' => 'Acme\SampleProject\User::getName']);
            $this->assertStringContainsString('1 reference to', $output);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }

        $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
        $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);
    }

    public function testTheScanIssuesOfALanguageServerAreReportedThroughItsSession(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Copy {}\n";
        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', $class);
        // before any file is opened
        [$language_server, $pipes] = $this->startLanguageServer(null, '');

        try {
            $this->startServer();

            $this->assertStringContainsString('DuplicateClass', $this->callTool('psalm_check', ['paths' => ['src']]));
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testAScanIssueOfALanguageServerResolvedOnDiskIsNoLongerReportedThroughItsSession(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Copy {}\n";
        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', $class);
        [$language_server, $pipes] = $this->startLanguageServer(null, '');

        try {
            $this->startServer();

            $output = $this->callTool('psalm_check', ['paths' => ['src']]);
            $this->assertMatchesRegularExpression('/DuplicateClass - src.(Copy|CopyAgain)\.php/', $output);
            // scanned again with another file that changed, it still has the issue
            file_put_contents(self::$tmpDir . '/src/Other.php', "<?php\nnamespace Acme\\SampleProject;\n");
            $this->assertStringContainsString('DuplicateClass', $this->callTool('psalm_check', ['paths' => ['src']]));
            // the other file, so that the one with the issue is still checked
            unlink(self::$tmpDir . (str_contains($output, 'DuplicateClass - src' . DIRECTORY_SEPARATOR . 'Copy.php')
                ? '/src/CopyAgain.php'
                : '/src/Copy.php'));

            $this->assertStringNotContainsString(
                'DuplicateClass',
                $this->callTool('psalm_check', ['paths' => ['src']]),
            );
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testTheFilesInheritingFromAFileWithScanIssuesKeepTheirParentInALanguageServer(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $root = (string) realpath(self::$tmpDir);
        $a = "<?php\nfinal class Foo {}\n";
        $b = "<?php\nfinal class Foo {}\nclass Base {\n    private ?string \$name = 'a';\n"
            . "    public function getName(): ?string { return \$this->name; }\n}\n";
        file_put_contents($root . '/src/A.php', $a);
        file_put_contents($root . '/src/B.php', $b);
        file_put_contents(
            $root . '/src/C.php',
            "<?php\nfinal class Child extends Base {\n    #[Override]\n"
                . "    public function getName(): ?string { return rand(0, 1) ? 'b' : null; }\n}\n",
        );
        file_put_contents(
            $root . '/src/D.php',
            "<?php\n/** @psalm-mutation-free */\n"
                . "function pureUse(Base \$b): ?string { return \$b->getName(); }\n",
        );
        [$language_server, $pipes] = $this->startLanguageServer($root . '/src/A.php', $a);

        try {
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => [
                'uri' => 'file://' . $root . '/src/B.php',
                'languageId' => 'php',
                'version' => 1,
                'text' => $b,
            ]]]);
            $this->assertStringContainsString('DuplicateClass', $this->readDiagnostics($pipes[1]));
            $this->startServer();

            $this->assertStringContainsString(
                'ImpureMethodCall',
                $this->callTool('psalm_check', ['paths' => ['src/D.php']]),
            );
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testTheFilesInheritingFromAFileWithScanIssuesKeepTheirParentWhenAnotherFileIsOpen(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $root = (string) realpath(self::$tmpDir);
        $a = "<?php\nfinal class Foo {}\n";
        file_put_contents($root . '/src/A.php', $a);
        file_put_contents(
            $root . '/src/B.php',
            "<?php\nfinal class Foo {}\nclass Base {\n    private ?string \$name = 'a';\n"
                . "    public function getName(): ?string { return \$this->name; }\n}\n",
        );
        file_put_contents(
            $root . '/src/C.php',
            "<?php\nfinal class Child extends Base {\n    #[Override]\n"
                . "    public function getName(): ?string { return rand(0, 1) ? 'b' : null; }\n}\n",
        );
        file_put_contents(
            $root . '/src/D.php',
            "<?php\n/** @psalm-mutation-free */\n"
                . "function pureUse(Base \$b): ?string { return \$b->getName(); }\n",
        );
        [$language_server, $pipes] = $this->startLanguageServer($root . '/src/A.php', $a);

        try {
            $this->startServer();

            $this->assertStringContainsString(
                'ImpureMethodCall',
                $this->callTool('psalm_check', ['paths' => ['src/D.php']]),
            );
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testABaselineChangedWhileTheLanguageServerRunsIsLoadedAgain(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm errorBaseline="psalm-baseline.xml"', $config),
        );
        $baseline = self::$tmpDir . '/psalm-baseline.xml';
        file_put_contents($baseline, '<?xml version="1.0" encoding="UTF-8"?><files/>');
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = (string) file_get_contents($file);
        [$language_server, $pipes] = $this->startLanguageServer($file, str_replace("return 'bar';", 'return 12345;', $contents));

        try {
            $this->startServer();

            $output = $this->callTool('psalm_check', ['paths' => ['src']]);
            $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);
            $this->assertSame(0, $this->countWorkers());

            file_put_contents($baseline, '<?xml version="1.0" encoding="UTF-8"?><files>'
                . '<file src="src/FileWithErrors.php">'
                . '<InvalidReturnType><code><![CDATA[int]]></code></InvalidReturnType></file></files>');

            $output = $this->callTool('psalm_check', ['paths' => ['src']]);
            $this->assertStringNotContainsString('InvalidReturnType', $output);
            $this->assertStringContainsString('InvalidReturnStatement', $output);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    /**
     * A plugin whose analysis of src/Slow.php writes the id of its process to started.txt and lasts until go.txt exists
     */
    private function writeSlowPlugin(): void
    {
        $dir = (string) realpath(self::$tmpDir);
        // of another data set
        @unlink($dir . '/started.txt');
        @unlink($dir . '/go.txt');
        file_put_contents($dir . '/SlowPlugin.php', strtr(<<<'PHP'
        <?php
        use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
        use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;

        final class SlowPlugin implements AfterFileAnalysisInterface
        {
            public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
            {
                if (basename($event->getStatementsSource()->getFilePath()) === 'Slow.php') {
                    file_put_contents('DIR/started.txt', (string) getmypid());
                    for ($i = 0; $i < 600 && !is_file('DIR/go.txt'); $i++) {
                        usleep(100_000);
                        clearstatcache();
                    }
                }
            }
        }
        PHP, ['DIR' => $dir]));
        // a server loads the project again if one of these was written in the second it started
        touch($dir . '/SlowPlugin.php', time() - 60);
        file_put_contents($dir . '/src/Slow.php', "<?php\nnamespace Acme\\SampleProject;\nfinal class Slow {}\n");
        $config = (string) file_get_contents($dir . '/psalm.xml');
        file_put_contents($dir . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins>' . FileHooksPlugin::getDeclaration('SlowPlugin', $dir . '/SlowPlugin.php') . '</plugins></psalm>',
            $config,
        ));
    }

    /**
     * The process of the analysis that started
     */
    private function waitForSlowAnalysis(): int
    {
        $started = self::$tmpDir . '/started.txt';
        $this->waitFor(static fn(): bool => is_file($started) && file_get_contents($started) !== '', 60);
        $pid = (int) file_get_contents($started);
        $this->assertGreaterThan(0, $pid);

        return $pid;
    }

    private function waitForTheEndOf(int $pid): void
    {
        $this->waitFor(static fn(): bool => !posix_kill($pid, 0));
        $this->assertFalse(posix_kill($pid, 0));
    }

    /**
     * @return iterable<string, array{int}>
     * @psalm-pure
     */
    public static function providerOtherFiles(): iterable
    {
        yield 'one file' => [0];
        // more than the threads, which then analyse them
        yield 'a directory' => [100];
    }

    #[DataProvider('providerOtherFiles')]
    public function testALongCheckDoesNotBlockTheLanguageServer(int $other_files): void
    {
        $this->skipWithoutFork();
        $this->initPsalm();
        $this->writeSlowPlugin();
        for ($i = 0; $i < $other_files; $i++) {
            file_put_contents(
                self::$tmpDir . "/src/Other$i.php",
                "<?php\nnamespace Acme\\SampleProject;\nfunction other$i(): int { return 'a'; }\n",
            );
        }
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = str_replace("return 'bar';", 'return 12345;', (string) file_get_contents($file));
        [$language_server, $pipes] = $this->startLanguageServer($file, $contents);

        try {
            $this->startServer();
            $this->send(['jsonrpc' => '2.0', 'id' => 99, 'method' => 'tools/call', 'params' => [
                'name' => 'psalm_check',
                'arguments' => ['paths' => [$other_files === 0 ? 'src/Slow.php' : 'src']],
            ]]);
            $pid = $this->waitForSlowAnalysis();

            // a request and an edit of the open file
            $this->sendToLanguageServer($pipes[0], ['id' => 2, 'method' => 'textDocument/hover', 'params' => [
                'textDocument' => ['uri' => 'file://' . (string) realpath($file)],
                'position' => ['line' => 5, 'character' => 12],
            ]]);
            $this->assertStringContainsString('"id":2', $this->readFromLanguageServer($pipes[1], '"id":2'));
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didChange', 'params' => [
                'textDocument' => ['uri' => 'file://' . (string) realpath($file), 'version' => 2],
                'contentChanges' => [['text' => str_replace('12345', "'text'", $contents)]],
            ]]);
            $this->assertStringContainsString('InvalidReturn', $this->readDiagnostics($pipes[1]));
            $this->assertTrue(posix_kill($pid, 0));

            file_put_contents(self::$tmpDir . '/go.txt', '');
            $response = $this->readResponse();
            $this->assertSame(99, self::at($response, 'id'));
            $this->assertStringContainsString(
                $other_files === 0 ? 'No issues found in 1 file.' : 'issues',
                self::string($response, 'result', 'content', 0, 'text'),
            );
            if ($other_files !== 0) {
                // of the workers
                $this->assertStringContainsString(
                    'InvalidReturnStatement - src' . DIRECTORY_SEPARATOR . 'Other9.php:3:',
                    self::string($response, 'result', 'content', 0, 'text'),
                );
            }
            $this->assertSame(0, $this->countWorkers());
            $this->waitForTheEndOf($pid);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testALongAnalysisOfAnOpenFileDoesNotBlockTheLanguageServer(): void
    {
        $this->skipWithoutFork();
        $this->initPsalm();
        $this->writeSlowPlugin();
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = str_replace("return 'bar';", 'return 12345;', (string) file_get_contents($file));
        [$language_server, $pipes] = $this->startLanguageServer($file, $contents);
        $uri = 'file://' . (string) realpath($file);
        $slow_uri = 'file://' . (string) realpath(self::$tmpDir . '/src/Slow.php');
        $slow = (string) file_get_contents(self::$tmpDir . '/src/Slow.php');

        try {
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => [
                'uri' => $slow_uri,
                'languageId' => 'php',
                'version' => 1,
                'text' => $slow . "undefined_function_1();\n",
            ]]]);
            $pid = $this->waitForSlowAnalysis();

            // the other file
            $hover = ['textDocument' => ['uri' => $uri], 'position' => ['line' => 5, 'character' => 12]];
            $this->sendToLanguageServer($pipes[0], ['id' => 2, 'method' => 'textDocument/hover', 'params' => $hover]);
            $output = $this->readFromLanguageServer($pipes[1], '"id":2');
            $this->assertStringContainsString('"id":2', $output);
            $this->assertStringNotContainsString('undefined_function_1', $output);

            // a request about the file waits for its analysis
            $this->sendToLanguageServer($pipes[0], ['id' => 3, 'method' => 'textDocument/hover', 'params' => [
                'textDocument' => ['uri' => $slow_uri],
                'position' => ['line' => 3, 'character' => 3],
            ]]);
            // a change of the file is analysed afterwards
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didChange', 'params' => [
                'textDocument' => ['uri' => $slow_uri, 'version' => 2],
                'contentChanges' => [['text' => $slow . "undefined_function_2();\n"]],
            ]]);
            $this->sendToLanguageServer($pipes[0], ['id' => 4, 'method' => 'textDocument/hover', 'params' => $hover]);
            $output = $this->readFromLanguageServer($pipes[1], '"id":4');
            $this->assertStringContainsString('"id":4', $output);
            $this->assertStringNotContainsString('"id":3', $output);
            $this->assertTrue(posix_kill($pid, 0));

            file_put_contents(self::$tmpDir . '/go.txt', '');
            $output = $this->readFromLanguageServer($pipes[1], 'undefined_function_2');
            $this->assertStringContainsString('"id":3', $output);
            $this->assertMatchesRegularExpression('/undefined_function_1.*"version":1.*undefined_function_2/s', $output);
            $this->waitForTheEndOf($pid);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    /**
     * Psalm only analyses the changed methods again, with what it knows from the analysis before
     */
    public function testTheUnchangedMethodsOfAChangedFileKeepTheirIssuesAndTypes(): void
    {
        $this->skipWithoutFork();
        $this->initPsalm();
        $file = self::$tmpDir . '/src/Methods.php';
        $code = "<?php\nnamespace Acme\\SampleProject;\nfinal class Methods\n{\n"
            . "    public function one(): int { return 1; }\n"
            . "    public function two(): int { \$two = 'b'; return \$two; }\n"
            . "    public function three(): int { return \$this->one(); }\n}\n";
        file_put_contents($file, str_replace("'b'", '2', $code));
        [$language_server, $pipes] = $this->startLanguageServer($file, str_replace("'b'", '2', $code));
        $uri = 'file://' . (string) realpath($file);

        $change = function (int $version, string $text) use ($pipes, $uri): string {
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didChange', 'params' => [
                'textDocument' => ['uri' => $uri, 'version' => $version],
                'contentChanges' => [['text' => $text]],
            ]]);

            return $this->readDiagnostics($pipes[1]);
        };

        try {
            $output = $change(2, $code);
            $this->assertStringContainsString('"line":5', $output);
            $this->assertStringNotContainsString('"line":4', $output);

            $output = $change(3, str_replace('return 1;', "return 'a';", $code));
            $this->assertStringContainsString('"line":4', $output);
            $this->assertStringContainsString('"line":5', $output);

            $output = $change(4, $code);
            $this->assertStringNotContainsString('"line":4', $output);
            $this->assertStringContainsString('"line":5', $output);

            $this->sendToLanguageServer($pipes[0], ['id' => 2, 'method' => 'textDocument/hover', 'params' => [
                'textDocument' => ['uri' => $uri],
                'position' => ['line' => 6, 'character' => 51],
            ]]);
            $this->assertStringContainsString(
                'function one',
                $this->readFromLanguageServer($pipes[1], '"id":2'),
            );

            $this->assertStringContainsString('"diagnostics":[]', $change(5, str_replace("'b'", '2', $code)));
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testAFileClosedDuringItsAnalysisGetsNoDiagnostics(): void
    {
        $this->skipWithoutFork();
        $this->initPsalm();
        $this->writeSlowPlugin();
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = str_replace("return 'bar';", 'return 12345;', (string) file_get_contents($file));
        [$language_server, $pipes] = $this->startLanguageServer($file, $contents);
        $slow_uri = 'file://' . (string) realpath(self::$tmpDir . '/src/Slow.php');

        try {
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => [
                'uri' => $slow_uri,
                'languageId' => 'php',
                'version' => 1,
                'text' => (string) file_get_contents(self::$tmpDir . '/src/Slow.php') . "undefined_function_1();\n",
            ]]]);
            $this->waitForSlowAnalysis();
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didClose', 'params' => [
                'textDocument' => ['uri' => $slow_uri],
            ]]);
            $this->assertStringContainsString('"diagnostics":[]', $this->readDiagnostics($pipes[1]));
            file_put_contents(self::$tmpDir . '/go.txt', '');

            // the analysis of the other file comes after it
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didChange', 'params' => [
                'textDocument' => ['uri' => 'file://' . (string) realpath($file), 'version' => 2],
                'contentChanges' => [['text' => str_replace('12345', "'text'", $contents)]],
            ]]);
            $output = $this->readFromLanguageServer($pipes[1], 'InvalidReturn');
            $this->assertStringContainsString('InvalidReturn', $output);
            $this->assertStringNotContainsString('undefined_function_1', $output);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerEndsOfACheck(): iterable
    {
        yield 'the call is cancelled' => ['cancel'];
        yield 'the client is killed' => ['client'];
        yield 'the language server is killed' => ['language server'];
    }

    #[DataProvider('providerEndsOfACheck')]
    public function testNoProcessOfACheckInTheLanguageServerIsLeft(string $end): void
    {
        $this->skipWithoutFork();
        $this->initPsalm();
        $this->writeSlowPlugin();
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = str_replace("return 'bar';", 'return 12345;', (string) file_get_contents($file));
        [$language_server, $pipes] = $this->startLanguageServer($file, $contents);

        try {
            $this->startServer();
            $this->send(['jsonrpc' => '2.0', 'id' => 99, 'method' => 'tools/call', 'params' => [
                'name' => 'psalm_check',
                'arguments' => ['paths' => ['src/Slow.php']],
            ]]);
            $pid = $this->waitForSlowAnalysis();

            if ($end === 'cancel') {
                $this->send([
                    'jsonrpc' => '2.0',
                    'method' => 'notifications/cancelled',
                    'params' => ['requestId' => 99],
                ]);
            } elseif ($end === 'client') {
                $this->assertIsResource($this->process);
                proc_terminate($this->process, 9);
            } else {
                proc_terminate($language_server, 9);
                // not the process that replaces it
                file_put_contents(self::$tmpDir . '/go.txt', '');
            }

            $this->waitForTheEndOf($pid);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    private function skipWithoutFork(): void
    {
        if (!extension_loaded('posix') || !extension_loaded('pcntl')) {
            $this->markTestSkipped('Needs posix and pcntl');
        }
    }

    public function testAClassThatIsDeletedIsUndefinedInTheLanguageServer(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $user = self::$tmpDir . '/src/User.php';
        file_put_contents($user, "<?php\nnamespace Acme\\SampleProject;\nfinal class User {}\n");
        $file = self::$tmpDir . '/src/UsesUser.php';
        $code = "<?php\nnamespace Acme\\SampleProject;\nfunction same(User \$user): User { return \$user; }\n";
        file_put_contents($file, $code);
        [$language_server, $pipes] = $this->startLanguageServer($file, $code);

        try {
            $this->startServer();

            $output = $this->callTool('psalm_check', ['paths' => ['src/UsesUser.php']]);
            $this->assertStringContainsString('No issues found in 1 file.', $output);

            unlink($user);

            $output = $this->callTool('psalm_check', ['paths' => ['src/UsesUser.php']]);
            $this->assertStringContainsString('UndefinedClass - src/UsesUser.php:3:15', $output);
            $this->assertSame(0, $this->countWorkers());

            // for the editor too, which tells of it
            $this->sendToLanguageServer($pipes[0], ['method' => 'workspace/didChangeWatchedFiles', 'params' => [
                'changes' => [['uri' => 'file://' . dirname((string) realpath($file)) . '/User.php', 'type' => 3]],
            ]]);
            $this->sendToLanguageServer($pipes[0], ['method' => 'textDocument/didSave', 'params' => [
                'textDocument' => ['uri' => 'file://' . (string) realpath($file)],
                'text' => $code,
            ]]);
            $this->assertStringContainsString('UndefinedClass', $this->readDiagnostics($pipes[1]));
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testAClientThatDoesNotReadDoesNotBlockTheLanguageServer(): void
    {
        $this->skipWithoutFork();

        $code = "<?php\nnamespace Acme\\SampleProject;\n";
        for ($i = 0; $i < 300; $i++) {
            $code .= "undefined_function_with_a_long_name_$i('a long argument, so that the snippet is long');\n";
        }
        file_put_contents(self::$tmpDir . '/src/Long.php', $code);
        $this->initPsalm();
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = str_replace("return 'bar';", 'return 12345;', (string) file_get_contents($file));
        $report_path = sys_get_temp_dir() . '/psalm-mcp-0123456789abcdef/check-1.json';
        [$language_server, $pipes] = $this->startLanguageServer($file, $contents);

        try {
            if (!defined('PSALM_VERSION')) {
                define('PSALM_VERSION', VersionUtils::getPsalmVersion());
            }
            $path = SharedSession::getPath(self::$tmpDir . '/psalm.xml');
            $this->assertNotNull($path);
            $client = SharedSession::connect($path);
            $this->assertNotNull($client);

            // more than the socket holds
            for ($i = 0; $i < 20; $i++) {
                $client->send(json_encode([
                    'name' => 'psalm_check',
                    'arguments' => ['paths' => ['src/Long.php']],
                    'report_path' => $report_path,
                ], JSON_THROW_ON_ERROR));
            }
            $this->waitFor(static fn(): bool => is_file($report_path), 60);
            $this->assertFileExists($report_path);

            $this->sendToLanguageServer($pipes[0], ['id' => 2, 'method' => 'textDocument/hover', 'params' => [
                'textDocument' => ['uri' => 'file://' . (string) realpath($file)],
                'position' => ['line' => 4, 'character' => 10],
            ]]);
            $this->assertStringContainsString('"id":2', $this->readFromLanguageServer($pipes[1], '"id":2'));

            $client->disconnect();
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
            // the checks still queued write the report again until the server stops, a check it started even after
            $this->waitFor(static function () use ($report_path): bool {
                @unlink($report_path);

                return @rmdir(dirname($report_path)) || !is_dir(dirname($report_path));
            });
        }
    }

    public function testTheLanguageServerAcceptsOnlyTextOfThisUser(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = str_replace("return 'bar';", 'return 12345;', (string) file_get_contents($file));
        [$language_server, $pipes] = $this->startLanguageServer($file, $contents);

        try {
            if (!defined('PSALM_VERSION')) {
                define('PSALM_VERSION', VersionUtils::getPsalmVersion());
            }
            $path = SharedSession::getPath(self::$tmpDir . '/psalm.xml');
            $this->assertNotNull($path);
            $perms = fileperms($path);
            $this->assertIsInt($perms);
            $this->assertSame(0600, $perms & 0777);

            // the bytes as they come: a call, not an object
            $client = connect($path, serializer: new PassthroughSerializer());
            $client->send(serialize(new ArrayObject()));
            $this->assertSame(Worker::encode(Worker::ACCEPTED, ''), $client->receive());
            $client->disconnect();

            $client = connect($path, serializer: new PassthroughSerializer());
            try {
                $client->send(serialize(str_repeat(' ', 16_000_000)));
                $answer = $client->receive();
            } catch (ChannelException) {
                $answer = null;
            }
            $this->assertNull($answer);
            $client->disconnect();
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testTheCodebaseOfALanguageServerIsNotUsedWithOtherOptions(): void
    {
        $this->skipWithoutFork();

        $this->initPsalm();
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        $contents = (string) file_get_contents($file);
        [$language_server, $pipes] = $this->startLanguageServer($file, str_replace("return 'bar';", 'return 12345;', $contents));

        try {
            $this->startServer([__DIR__ . '/../../psalm-mcp', '--ignore-baseline']);

            $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
            $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);
        } finally {
            proc_terminate($language_server);
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($language_server);
        }
    }

    public function testUnusedVariablesTurnedOffInTheConfigAreNotReported(): void
    {
        $this->initPsalmWithoutUnusedVariables();
        $this->startServer();

        $output = $this->callTool('psalm_check', []);
        $this->assertStringContainsString('UnusedClass - src/FileWithErrors.php:3:', $output);
        $this->assertStringContainsString('1 issue found', $output);
    }

    public function testTheLanguageServerDoesNotReportUnusedVariablesTurnedOffInTheConfig(): void
    {
        $file = $this->initPsalmWithoutUnusedVariables();

        // checks that the file has no diagnostics
        [$language_server, $pipes] = $this->startLanguageServer($file, (string) file_get_contents($file));

        proc_terminate($language_server);
        fclose($pipes[0]);
        fclose($pipes[1]);
        proc_close($language_server);
    }

    private function initPsalmWithoutUnusedVariables(): string
    {
        $file = self::$tmpDir . '/src/FileWithErrors.php';
        file_put_contents(
            $file,
            "<?php\nfunction f(int \$a): int { \$unused = 5; return \$a; }\nfinal class Unused {}\n",
        );
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm findUnusedVariablesAndParams="false"', $config),
        );

        return $file;
    }

    /**
     * @param resource $input
     * @param array<string, mixed> $message
     */
    private function sendToLanguageServer(mixed $input, array $message): void
    {
        $body = json_encode($message + ['jsonrpc' => '2.0'], JSON_THROW_ON_ERROR);
        fwrite($input, 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body);
    }

    /**
     * The messages that the language server sent, up to its last diagnostics
     *
     * @param resource $output
     */
    private function readDiagnostics(mixed $output, int $seconds = 60): string
    {
        $messages = $this->readFromLanguageServer($output, '"diagnostics":', $seconds);

        return substr($messages, (int) strrpos($messages, 'publishDiagnostics'));
    }

    /**
     * What the language server sends until it sends the text
     *
     * @param resource $output
     */
    private function readFromLanguageServer(mixed $output, string $text, int $seconds = 30): string
    {
        $messages = '';
        $this->waitFor(static function () use ($output, $text, &$messages): bool {
            $messages .= (string) fread($output, 65_536);
            return str_contains($messages, $text);
        }, $seconds);

        return $messages;
    }

    /**
     * The processes that the server runs
     *
     * @return list<string>
     */
    private function workerPids(): array
    {
        $status = is_resource($this->process) ? proc_get_status($this->process) : ['pid' => 0];
        exec('pgrep -P ' . $status['pid'], $pids);

        return $pids;
    }

    /**
     * The number of processes that the server runs
     */
    private function countWorkers(): int
    {
        return count($this->workerPids());
    }

    /**
     * A language server whose editor has the file open with this text, or no file when it is null
     *
     * @return array{resource, array{resource, resource}} the process, and its pipes, since it stops when they close
     */
    private function startLanguageServer(?string $file, string $text): array
    {
        $this->skipWithoutFork();

        $root = (string) realpath(self::$tmpDir);
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/../../psalm-language-server', '--root=' . $root],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', self::$tmpDir . '/lsp-stderr.txt', 'w']],
            $pipes,
            $root,
            self::getServerEnvironment(),
        );

        if (!is_resource($process) || !isset($pipes[0], $pipes[1])) {
            throw new RuntimeException('Could not start psalm-language-server');
        }

        $messages = [
            ['id' => 1, 'method' => 'initialize', 'params' => [
                'processId' => getmypid(),
                'rootUri' => 'file://' . $root,
                'capabilities' => (object) [],
            ]],
            ['method' => 'initialized', 'params' => (object) []],
        ];

        if ($file !== null) {
            $messages[] = ['method' => 'textDocument/didOpen', 'params' => ['textDocument' => [
                'uri' => 'file://' . $root . '/src/' . basename($file),
                'languageId' => 'php',
                'version' => 1,
                'text' => $text,
            ]]];
        }

        foreach ($messages as $message) {
            $this->sendToLanguageServer($pipes[0], $message);
        }

        // a message doesn't end with a line break
        stream_set_blocking($pipes[1], false);

        if ($file === null) {
            // the server answers once it has scanned the project
            $this->readFromLanguageServer($pipes[1], '"id":1', 60);
        } else {
            $this->assertStringContainsString('"diagnostics":[]', $this->readDiagnostics($pipes[1]));
        }

        return [$process, [$pipes[0], $pipes[1]]];
    }

    public function testTheWholeProjectIsCheckedInTheCodebaseOfTheWorker(): void
    {
        // each process that loads the project writes its id
        file_put_contents(
            self::$tmpDir . '/src/Pid.php',
            '<?php file_put_contents(__DIR__ . "/pids", (string) getmypid() . "\n", FILE_APPEND);',
        );
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm autoloader="src/Pid.php"', $config),
        );
        $this->startServer();

        $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
        $this->assertStringContainsString('InvalidReturnType', $output);

        $output = $this->callTool('psalm_check', []);
        $this->assertCount(1, array_unique((array) file(self::$tmpDir . '/src/pids', FILE_IGNORE_NEW_LINES)));
        $this->assertStringContainsString('InvalidReturnType', $output);
        $this->assertStringContainsString('2 issues found in 2 files.', $output);
    }

    public function testATypeCoverageBelowTheMinimumIsReported(): void
    {
        file_put_contents(self::$tmpDir . '/src/FileWithErrors.php', "<?php\n\$typed = 1;\necho \$typed;\n");
        file_put_contents(
            self::$tmpDir . '/src/Mixed.php',
            "<?php\nfunction mixed(array \$a): void { \$b = \$a['b']; }\n",
        );
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm minTypeCoverage="100"', $config),
        );
        $this->startServer();

        $below = '% is below the minimum of 100.00%, so a full `psalm` run fails.';
        $output = $this->callTool('psalm_check', []);
        $this->assertStringContainsString($below, $output);

        // a check of paths measures nothing, and doesn't change what the last full one found
        $this->assertStringNotContainsString('Type coverage', $this->callTool('psalm_check', ['paths' => ['src']]));
        $this->assertStringContainsString($below, $this->callTool('psalm_check', ['types' => ['InvalidReturnType']]));

        unlink(self::$tmpDir . '/src/Mixed.php');
        $this->assertStringNotContainsString('Type coverage', $this->callTool('psalm_check', []));
    }

    public function testACallThatFiltersTheIssuesDoesNotAnalyseAnUnchangedProjectAgain(): void
    {
        $this->initPsalm();
        $dir = self::$tmpDir;
        file_put_contents($dir . '/LogPlugin.php', <<<'PHP'
            <?php
            use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
            use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;

            final class LogPlugin implements AfterFileAnalysisInterface
            {
                public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
                {
                    if (basename($event->getStatementsSource()->getFilePath()) === 'FileWithErrors.php') {
                        file_put_contents(__DIR__ . '/analyses.txt', "1\n", FILE_APPEND);
                    }
                }
            }
            PHP);
        // a server loads the project again if one of these was written in the second it started
        touch($dir . '/LogPlugin.php', time() - 60);
        $config = (string) file_get_contents($dir . '/psalm.xml');
        file_put_contents($dir . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="LogPlugin.php" /></plugins></psalm>',
            $config,
        ));
        $this->startServer();
        $filtered = ['types' => ['InvalidReturnType']];

        $this->assertStringContainsString('InvalidReturnType', $this->callTool('psalm_check', []));
        $this->assertStringStartsWith('1 issue of type InvalidReturnType', $this->callTool('psalm_check', $filtered));
        $this->assertCount(1, self::readLines($dir . '/analyses.txt'));

        // the taint analysis is another one
        $this->callTool('psalm_trace', []);
        $this->callTool('psalm_trace', ['types' => ['TaintedHtml']]);
        $this->callTool('psalm_check', $filtered);
        $this->assertCount(2, self::readLines($dir . '/analyses.txt'));

        // without a filter, the project is analysed again
        $this->callTool('psalm_check', []);
        $this->assertCount(3, self::readLines($dir . '/analyses.txt'));

        file_put_contents($dir . '/src/FileWithErrors.php', '<?php function nowFixed(): int { return 1; }');
        $this->assertStringStartsWith('0 issues of type InvalidReturnType', $this->callTool('psalm_check', $filtered));
        $this->assertCount(4, self::readLines($dir . '/analyses.txt'));
    }

    public function testTheIssuesFoundWhileScanningAreReportedByEveryCheck(): void
    {
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Copy {}\n";
        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', $class);
        $this->initPsalm();
        $this->startServer();

        $this->assertStringContainsString('DuplicateClass - src/CopyAgain.php:4:', $this->callTool('psalm_check', []));
        $this->assertStringContainsString('DuplicateClass - src/CopyAgain.php:4:', $this->callTool('psalm_check', []));

        $output = $this->callTool('psalm_check', ['paths' => ['src/CopyAgain.php']]);
        $this->assertStringContainsString('DuplicateClass - src/CopyAgain.php:4:', $output);

        $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php']]);
        $this->assertStringNotContainsString('DuplicateClass', $output);

        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', str_replace('Copy', 'Other', $class));

        $this->assertStringNotContainsString('DuplicateClass', $this->callTool('psalm_check', []));
    }

    public function testAnIssueFoundWhileScanningIsGoneOnceTheFileItDependsOnChanges(): void
    {
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Copy {}\n";
        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', $class);
        $this->initPsalm();
        $this->startServer();

        $this->assertStringContainsString('DuplicateClass - src/CopyAgain.php:4:', $this->callTool('psalm_check', []));

        file_put_contents(self::$tmpDir . '/src/Copy.php', str_replace('Copy', 'Other', $class));

        foreach ([1, 2] as $_) {
            $this->assertStringNotContainsString('DuplicateClass', $this->callTool('psalm_check', []));
        }

        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        $this->assertStringContainsString('DuplicateClass', $this->callTool('psalm_check', []));

        unlink(self::$tmpDir . '/src/Copy.php');

        foreach ([1, 2] as $_) {
            $this->assertStringNotContainsString('DuplicateClass', $this->callTool('psalm_check', []));
        }
    }

    public function testTheIssuesFoundWhileScanningAgainAFileInheritingFromAChangedOneReplaceThoseFoundBefore(): void
    {
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nclass %s extends %s {}\n";
        file_put_contents(self::$tmpDir . '/src/Base.php', sprintf($class, 'Base', 'Child'));
        file_put_contents(self::$tmpDir . '/src/Child.php', sprintf($class, 'Child', 'Base'));
        $this->initPsalm();
        $this->startServer();

        $this->assertStringContainsString('CircularReference - src/Base.php:4:', $this->callTool('psalm_check', []));

        file_put_contents(self::$tmpDir . '/src/Child.php', "<?php\nnamespace Acme\\SampleProject;\n\nclass Child {}\n");

        $this->assertStringNotContainsString('CircularReference', $this->callTool('psalm_check', []));

        file_put_contents(self::$tmpDir . '/src/Child.php', sprintf($class, 'Child', 'Base'));

        foreach ([1, 2] as $_) {
            $this->assertStringContainsString('CircularReference', $this->callTool('psalm_check', []));
        }
    }

    public function testAnIssueFoundWhileScanningIsGoneOnceTheFileItInheritsFromIsDeleted(): void
    {
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nclass %s extends %s {}\n";
        file_put_contents(self::$tmpDir . '/src/Base.php', sprintf($class, 'Base', 'Child'));
        file_put_contents(self::$tmpDir . '/src/Child.php', sprintf($class, 'Child', 'Base'));
        $this->initPsalm();
        $this->startServer();

        $this->assertStringContainsString('CircularReference - src/Base.php:4:', $this->callTool('psalm_check', []));

        unlink(self::$tmpDir . '/src/Child.php');

        foreach ([1, 2] as $_) {
            $this->assertStringNotContainsString('CircularReference', $this->callTool('psalm_check', []));
        }
    }

    public function testAnIssueHandlerThatSuppressesAnIssueFoundWhileScanningIsUsed(): void
    {
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Copy {}\n";
        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', $class);
        file_put_contents(self::$tmpDir . '/src/Third.php', str_replace('Copy', 'Third', $class));
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '</projectFiles>',
            '</projectFiles><issueHandlers><DuplicateClass>'
                . '<errorLevel type="suppress"><file name="src/CopyAgain.php"/></errorLevel>'
                . '<errorLevel type="suppress"><file name="src/Third.php"/></errorLevel>'
                . '</DuplicateClass></issueHandlers>',
            $config,
        ));
        $this->startServer();

        foreach ([1, 2] as $_) {
            $output = $this->callTool('psalm_check', []);
            $this->assertStringContainsString('InvalidReturnType', $output);
            $this->assertStringNotContainsString('DuplicateClass -', $output);
            $this->assertSame(1, substr_count($output, 'UnusedIssueHandlerSuppression'));
            $this->assertStringContainsString('Third.php was not thrown', $output);
        }

        file_put_contents(self::$tmpDir . '/src/Third.php', $class);

        $output = $this->callTool('psalm_check', []);
        $this->assertStringNotContainsString('DuplicateClass -', $output);
        $this->assertStringNotContainsString('UnusedIssueHandlerSuppression', $output);
    }

    public function testAnIssueHandlerThatSuppressedAnIssueFoundWhileScanningIsUnusedOnceTheIssueIsGone(): void
    {
        $class = "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Copy {}\n";
        file_put_contents(self::$tmpDir . '/src/Copy.php', $class);
        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', $class);
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '</projectFiles>',
            '</projectFiles><issueHandlers><DuplicateClass>'
                . '<errorLevel type="suppress"><file name="src/CopyAgain.php"/></errorLevel>'
                . '</DuplicateClass></issueHandlers>',
            $config,
        ));
        $this->startServer();

        $this->assertStringNotContainsString('UnusedIssueHandlerSuppression', $this->callTool('psalm_check', []));

        file_put_contents(self::$tmpDir . '/src/CopyAgain.php', str_replace('Copy', 'Other', $class));

        foreach ([1, 2] as $_) {
            $output = $this->callTool('psalm_check', []);
            $this->assertStringNotContainsString('DuplicateClass -', $output);
            $this->assertStringContainsString('CopyAgain.php was not thrown', $output);
        }
    }

    public function testTheIssuesOfTheStubsAreReportedByEveryCheck(): void
    {
        $this->initPsalmWithAStubWithAnIssue('');
        $this->startServer();

        $this->assertStringContainsString('Unrecognised annotation @psalm-supress', $this->callTool('psalm_check', []));

        file_put_contents(self::$tmpDir . '/src/Added.php', "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Added {}\n");

        foreach ([1, 2] as $_) {
            $this->assertStringContainsString(
                'Unrecognised annotation @psalm-supress',
                $this->callTool('psalm_check', []),
            );
        }
    }

    public function testAnIssueHandlerThatSuppressesAnIssueOfAStubIsUsedByEveryCheck(): void
    {
        $this->initPsalmWithAStubWithAnIssue(
            '<issueHandlers><InvalidDocblock>'
                . '<errorLevel type="suppress"><file name="stub.phpstub"/></errorLevel>'
                . '</InvalidDocblock></issueHandlers>',
        );
        $this->startServer();

        $output = $this->callTool('psalm_check', []);
        $this->assertStringNotContainsString('@psalm-supress', $output);
        $this->assertStringNotContainsString('UnusedIssueHandlerSuppression', $output);

        file_put_contents(self::$tmpDir . '/src/Added.php', "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Added {}\n");

        foreach ([1, 2] as $_) {
            $output = $this->callTool('psalm_check', []);
            $this->assertStringNotContainsString('@psalm-supress', $output);
            $this->assertStringNotContainsString('UnusedIssueHandlerSuppression', $output);
        }
    }

    private function initPsalmWithAStubWithAnIssue(string $issue_handlers): void
    {
        $this->initPsalm();
        file_put_contents(self::$tmpDir . '/stub.phpstub', <<<'PHP'
            <?php
            final class StubbedThing
            {
                /**
                 * @psalm-supress MixedReturnStatement
                 */
                public function get(): string {}
            }
            PHP);
        // a server loads the project again if it was written in the second it started
        touch(self::$tmpDir . '/stub.phpstub', time() - 60);
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace(
            '</projectFiles>',
            '</projectFiles><stubs><file name="stub.phpstub"/></stubs>' . $issue_handlers,
            $config,
        ));
    }

    public function testTheIssuesOfThePluginsThatHandleTheCodebaseBeingPopulatedAreReportedByEveryCheck(): void
    {
        $this->initPsalm();
        $dir = self::$tmpDir;
        file_put_contents($dir . '/PopulatedPlugin.php', <<<'PHP'
            <?php
            use Psalm\Issue\PluginIssue;
            use Psalm\IssueBuffer;
            use Psalm\Plugin\EventHandler\AfterCodebasePopulatedInterface;
            use Psalm\Plugin\EventHandler\Event\AfterCodebasePopulatedEvent;

            final class PopulatedIssue extends PluginIssue
            {
            }

            final class PopulatedPlugin implements AfterCodebasePopulatedInterface
            {
                public static function afterCodebasePopulated(AfterCodebasePopulatedEvent $event): void
                {
                    $storage = $event->getCodebase()->classlike_storage_provider->get('acme\sampleproject\populated');
                    if ($storage->location !== null) {
                        IssueBuffer::maybeAdd(new PopulatedIssue('populated', $storage->location));
                    }
                }
            }
            PHP);
        // a server loads the project again if one of these was written in the second it started
        touch($dir . '/PopulatedPlugin.php', time() - 60);
        file_put_contents($dir . '/src/Populated.php', "<?php\nnamespace Acme\\SampleProject;\n\nfinal class Populated {}\n");
        $config = (string) file_get_contents($dir . '/psalm.xml');
        file_put_contents($dir . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins>' . FileHooksPlugin::getDeclaration('PopulatedPlugin', $dir . '/PopulatedPlugin.php') . '</plugins></psalm>',
            $config,
        ));
        $this->startServer();

        $this->assertStringContainsString('PopulatedIssue - src/Populated.php:4:', $this->callTool('psalm_check', []));
        $this->assertStringContainsString('PopulatedIssue - src/Populated.php:4:', $this->callTool('psalm_check', []));

        $output = $this->callTool('psalm_check', ['paths' => ['src/Populated.php']]);
        $this->assertStringContainsString('PopulatedIssue - src/Populated.php:4:', $output);

        file_put_contents($dir . '/src/Populated.php', "<?php\nnamespace Acme\\SampleProject;\n\n\nfinal class Populated {}\n");

        foreach ([1, 2] as $_) {
            $this->assertStringContainsString('PopulatedIssue - src/Populated.php:5:', $this->callTool('psalm_check', []));
        }
    }

    public function testTheUnusedCodeAndSuppressionsOfTheWholeProjectAreCheckedAgainAfterAChange(): void
    {
        file_put_contents(self::$tmpDir . '/src/Helper.php', <<<'PHP'
            <?php
            namespace Acme\SampleProject;

            final class Helper
            {
                public static function help(): int
                {
                    /** @psalm-suppress MixedAssignment */
                    $value = $GLOBALS['value'];
                    return (int) $value;
                }
            }

            echo Helper::help();
            PHP);
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm findUnusedPsalmSuppress="true"', $config),
        );
        $this->startServer();

        $output = $this->callTool('psalm_check', []);
        $this->assertStringNotContainsString('PossiblyUnusedMethod', $output);
        $this->assertStringNotContainsString('UnusedPsalmSuppress', $output);

        $file = self::$tmpDir . '/src/Helper.php';
        $contents = (string) file_get_contents($file);
        file_put_contents($file, str_replace(
            ['Helper::help()', "\$GLOBALS['value']"],
            ['Helper::class', "'1'"],
            $contents,
        ));

        $output = $this->callTool('psalm_check', []);
        $this->assertStringContainsString('PossiblyUnusedMethod - src/Helper.php:6:', $output);
        $this->assertStringContainsString('UnusedPsalmSuppress - src/Helper.php:8:', $output);

        file_put_contents($file, $contents);

        $output = $this->callTool('psalm_check', []);
        $this->assertStringNotContainsString('PossiblyUnusedMethod', $output);
        $this->assertStringNotContainsString('UnusedPsalmSuppress', $output);
    }

    public function testTheTaintIssuesOfTheWholeProjectAreCheckedAgainAfterAChange(): void
    {
        file_put_contents(self::$tmpDir . '/src/Input.php', <<<'PHP'
            <?php
            namespace Acme\SampleProject;

            final class Input
            {
                public static function name(): string
                {
                    return (string) $_GET['name'];
                }
            }
            PHP);
        file_put_contents(self::$tmpDir . '/src/Page.php', "<?php\nnamespace Acme\\SampleProject;\n\necho Input::name();\n");
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('runTaintAnalysis="false"', 'runTaintAnalysis="true"', $config),
        );
        $this->startServer();

        $this->assertStringContainsString('TaintedHtml - src/Page.php:4:1', $this->callTool('psalm_check', []));

        $file = self::$tmpDir . '/src/Input.php';
        $contents = (string) file_get_contents($file);
        file_put_contents($file, str_replace("(string) \$_GET['name']", "'name'", $contents));

        $this->assertStringNotContainsString('src/Page.php', $this->callTool('psalm_check', []));
        $this->assertSame('No taint issue found there.', $this->callTool('psalm_trace', ['file' => 'src/Page.php']));

        file_put_contents($file, $contents);

        $this->assertStringContainsString('TaintedHtml - src/Page.php:4:1', $this->callTool('psalm_check', []));
        $output = $this->callTool('psalm_trace', ['file' => 'src/Page.php']);
        $this->assertStringContainsString("  1. \$_GET at src/Input.php:8:", $output);
        $this->assertStringContainsString('call to echo at src/Page.php:4:', $output);
    }

    public function testTheInfoIssuesOfALenientLevelAreReportedAsBugsToFix(): void
    {
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace('errorLevel="1"', 'errorLevel="7"', $config));
        $this->startServer();

        foreach ([['paths' => ['src/FileWithErrors.php']], []] as $arguments) {
            $output = $this->callTool('psalm_check', $arguments);
            $this->assertStringContainsString('InvalidReturnType', $output);
            $this->assertStringContainsString('errorLevel is 7 in psalm.xml, not 1', $output);
            $this->assertStringContainsString('INFO issues are bugs', $output);
        }

        $output = $this->callTool('psalm_check', ['paths' => ['src/FileWithErrors.php'], 'show_info' => false]);
        $this->assertStringNotContainsString('InvalidReturnType', $output);
        $this->assertStringContainsString('the stricter levels report more issues', $output);
    }

    public function testALongResultIsCutAndWrittenToAReport(): void
    {
        $code = "<?php\nnamespace Acme\\SampleProject;\n";
        for ($i = 0; $i < 300; $i++) {
            $code .= "undefined_function_with_a_long_name_$i('a long argument, so that the snippet is long');\n";
        }
        file_put_contents(self::$tmpDir . '/src/Long.php', $code);
        $this->initPsalm();
        $this->startServer();

        // of the given paths, and of the whole project
        $reports = [];
        foreach ([['paths' => ['src']], []] as $arguments) {
            $output = $this->callTool('psalm_check', $arguments);
            $this->assertStringContainsString('302 issues' . "\n", $output);
            $this->assertStringContainsString('UndefinedFunction 300', $output);
            $this->assertSame(1, preg_match('/Showing (\d+) of 302: (\d+) issues NOT shown/', $output, $matches));
            $this->assertSame(302, (int) $matches[1] + (int) $matches[2]);

            $this->assertSame(1, preg_match('/with their taint traces: (.+)$/m', $output, $matches));
            $report = trim($matches[1]);
            $this->assertFileExists($report);
            /** @var mixed $issues */
            $issues = json_decode((string) file_get_contents($report), true);
            $this->assertIsArray($issues);
            $this->assertCount(302, $issues);
            $reports[] = $report;

            $output = $this->callTool('psalm_check', $arguments + ['types' => ['InvalidReturnType']]);
            $this->assertStringContainsString('1 issue of type InvalidReturnType', $output);
            $this->assertStringNotContainsString('UndefinedFunction', $output);
            $this->assertStringContainsString('Of all types: 302 issues found in 2 files.', $output);
        }

        if (is_resource($this->stdin)) {
            fclose($this->stdin);
        }
        $this->assertNull($this->readLine());
        if (is_resource($this->process)) {
            proc_close($this->process);
        }
        foreach ($reports as $report) {
            $this->assertFileDoesNotExist($report);
        }
    }

    public function testTheReportsAreRemovedWhenASignalStopsTheServer(): void
    {
        if (!extension_loaded('pcntl')) {
            $this->markTestSkipped('Needs pcntl');
        }

        $this->initPsalm();
        $this->startServer();

        $output = $this->callTool('psalm_check', ['paths' => ['src'], 'types' => ['InvalidReturnType']]);
        $this->assertSame(1, preg_match('/with their taint traces: (.+)$/m', $output, $matches));
        $report = trim($matches[1]);
        $this->assertFileExists($report);
        $this->assertSame('0700', sprintf('%04o', (int) fileperms(dirname($report)) & 0777));

        if (is_resource($this->process)) {
            proc_terminate($this->process);
        }
        $this->assertNull($this->readLine());

        $this->assertDirectoryDoesNotExist(dirname($report));
    }

    /**
     * @return iterable<string, array{string}>
     * @psalm-pure
     */
    public static function providerStops(): iterable
    {
        yield 'a signal' => ['signal'];
        yield 'the end of the input' => ['end'];
        yield 'a cancellation' => ['cancellation'];
    }

    #[DataProvider('providerStops')]
    public function testNoProcessOfAStoppedCheckIsLeft(string $stop): void
    {
        if (!extension_loaded('pcntl') || !extension_loaded('posix')) {
            $this->markTestSkipped('Needs pcntl and posix');
        }

        $this->initPsalm();
        // loaded after Psalm restarted itself without Xdebug
        file_put_contents(
            self::$tmpDir . '/src/Slow.php',
            '<?php file_put_contents(__DIR__ . "/slow.pid", (string) getmypid()); sleep(60);',
        );
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm autoloader="src/Slow.php"', $config),
        );
        $this->startServer();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_check',
            'arguments' => (object) [],
        ]]);

        $pid = 0;
        $this->waitFor(static function () use (&$pid): bool {
            $pid = (int) @file_get_contents(self::$tmpDir . '/src/slow.pid');
            return $pid > 0;
        });
        $this->assertTrue(posix_kill($pid, 0));

        if ($stop === 'signal' && is_resource($this->process)) {
            proc_terminate($this->process);
        } elseif ($stop === 'end' && is_resource($this->stdin)) {
            fclose($this->stdin);
        } else {
            $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 1]]);
        }

        $this->waitFor(static fn(): bool => !posix_kill($pid, 0));
        $this->assertFalse(posix_kill($pid, 0));
    }

    /**
     * @param callable(): bool $condition
     */
    private function waitFor(callable $condition, int $seconds = 10): void
    {
        for ($i = 0; $i < $seconds * 20 && !$condition(); $i++) {
            usleep(50_000);
        }
    }

    public function testAPingIsAnsweredWhileTheWholeProjectIsChecked(): void
    {
        $this->skipOnWindows();
        $this->initPsalm();
        $this->startServer();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_check',
            'arguments' => (object) [],
        ]]);
        $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']);

        $this->assertSame(['jsonrpc' => '2.0', 'id' => 2, 'result' => []], $this->readResponse());

        $response = $this->readResponse();
        $this->assertSame(1, self::at($response, 'id'));
        $this->assertStringContainsString('2 issues found in 1 file.', self::string($response, 'result', 'content', 0, 'text'));
    }

    public function testAFixWaitsForTheCheckOfTheWholeProject(): void
    {
        $this->skipOnWindows();
        // slows the check down: the worker loads it, `psalm --alter` doesn't
        file_put_contents(
            self::$tmpDir . '/src/Slow.php',
            '<?php if (in_array("--worker", (array) ($_SERVER["argv"] ?? []), true)) { sleep(3); }',
        );
        $this->initPsalm();
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(
            self::$tmpDir . '/psalm.xml',
            str_replace('<psalm', '<psalm autoloader="src/Slow.php"', $config),
        );
        $this->startServer();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_check',
            'arguments' => (object) [],
        ]]);
        $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_fix',
            'arguments' => ['types' => ['MissingReturnType']],
        ]]);

        $this->assertSame(1, self::at($this->readResponse(), 'id'));
        $this->assertSame(2, self::at($this->readResponse(), 'id'));
    }

    public function testACancelledCheckIsStoppedAndGetsNoResponse(): void
    {
        $this->skipOnWindows();
        $this->initPsalm();
        $this->startServer();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_check',
            'arguments' => (object) [],
        ]]);
        $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/cancelled', 'params' => ['requestId' => 1]]);
        // it waits for the first check to stop
        $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_check',
            'arguments' => (object) [],
        ]]);
        $this->send(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'ping']);

        $this->assertSame(3, self::at($this->readResponse(), 'id'));
        $this->assertSame(2, self::at($this->readResponse(), 'id'));
    }

    public function testClosingTheInputStopsTheCheckThatRuns(): void
    {
        $this->skipOnWindows();
        $this->initPsalm();
        $this->startServer();

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'psalm_check',
            'arguments' => (object) [],
        ]]);
        $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']);
        $this->assertSame(2, self::at($this->readResponse(), 'id'));

        if (is_resource($this->stdin)) {
            fclose($this->stdin);
        }

        $this->assertNull($this->readLine(), 'the check was answered');
    }

    public function testACrashedAnalysisLeavesNoIssuesBehind(): void
    {
        $this->initPsalm();
        $dir = self::$tmpDir;
        file_put_contents($dir . '/CrashPlugin.php', <<<'PHP'
            <?php
            use Psalm\Plugin\EventHandler\AfterFileAnalysisInterface;
            use Psalm\Plugin\EventHandler\Event\AfterFileAnalysisEvent;

            final class CrashPlugin implements AfterFileAnalysisInterface
            {
                public static function afterAnalyzeFile(AfterFileAnalysisEvent $event): void
                {
                    if (basename($event->getStatementsSource()->getFilePath()) !== 'FileWithErrors.php') {
                        return;
                    }

                    file_put_contents(__DIR__ . '/pids.txt', getmypid() . "\n", FILE_APPEND);
                    if (is_file(__DIR__ . '/crash.txt')) {
                        throw new RuntimeException('test analysis crash');
                    }
                }
            }
            PHP);
        // a server loads the project again if one of these was written in the second it started
        touch($dir . '/CrashPlugin.php', time() - 60);
        $config = (string) file_get_contents($dir . '/psalm.xml');
        file_put_contents($dir . '/psalm.xml', str_replace(
            '</psalm>',
            '<plugins><plugin filename="CrashPlugin.php" /></plugins></psalm>',
            $config,
        ));
        $this->startServer([__DIR__ . '/../../psalm-mcp', '--threads=1']);

        $check = ['paths' => ['src/FileWithErrors.php']];
        $this->assertStringContainsString('InvalidReturnType', $this->callTool('psalm_check', $check));
        $this->callFailingTool('psalm_check', ['paths' => ['no-such-file.php']]);
        $this->assertStringContainsString('InvalidReturnType', $this->callTool('psalm_check', $check));
        $this->assertCount(1, array_unique(self::readLines($dir . '/pids.txt')), 'an error kept the worker');

        touch($dir . '/crash.txt');
        $this->assertStringContainsString('test analysis crash', $this->callFailingTool('psalm_check', $check));
        $pids = self::readLines($dir . '/pids.txt');
        $crashed = end($pids);

        unlink($dir . '/crash.txt');
        file_put_contents($dir . '/src/FileWithErrors.php', '<?php function nowFixed(): int { return 1; }');
        $this->assertStringContainsString('No issues found in 1 file.', $this->callTool('psalm_check', $check));
        $pids = self::readLines($dir . '/pids.txt');
        $this->assertNotSame($crashed, end($pids), 'a crash stopped the worker');
    }

    public function testWithoutAConfigTheToolsSayHowToCreateOne(): void
    {
        $this->startServer();

        $result = $this->request('tools/call', ['name' => 'psalm_check', 'arguments' => (object) []]);
        $this->assertTrue(self::at($result, 'isError'));
        $this->assertStringContainsString('vendor/bin/psalm --init', self::string($result, 'content', 0, 'text'));

        $result = $this->request('tools/call', ['name' => 'psalm_explain', 'arguments' => ['issue' => '11']]);
        $this->assertFalse(self::at($result, 'isError'));
        $this->assertStringStartsWith('# InvalidReturnType', self::string($result, 'content', 0, 'text'));

        $this->initPsalm();

        $output = $this->callTool('psalm_check', ['paths' => ['src']]);
        $this->assertStringContainsString('InvalidReturnType - src/FileWithErrors.php:5:', $output);
    }

    private function dumpAutoload(): void
    {
        (new Process(['composer', 'dump-autoload', '--no-plugins'], self::$tmpDir, null, null, 120))->mustRun();
    }

    private function skipOnWindows(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('On Windows, psalm-mcp handles one message at a time');
        }
    }

    private function initPsalm(): void
    {
        $this->runPsalmInit(1);
        $config = (string) file_get_contents(self::$tmpDir . '/psalm.xml');
        file_put_contents(self::$tmpDir . '/psalm.xml', str_replace('<psalm', '<psalm runTaintAnalysis="false"', $config));
    }

    /**
     * @param list<string> $command the PHP script and its arguments
     * @param array<string, string> $env
     */
    private function startServer(array $command = [__DIR__ . '/../../psalm-mcp'], array $env = []): void
    {
        // one file per server: on Windows, a file deleted while a process still has it open can't be created
        // again until that process exits, and the wrapper amphp starts the whole-project run with can outlive the server
        $this->stderr = self::$tmpDir . '/mcp-stderr-' . uniqid() . '.txt';

        // a file, so that a full pipe can't block the server
        $process = proc_open(
            [PHP_BINARY, ...$command],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $this->stderr, 'w']],
            $pipes,
            self::$tmpDir,
            [...self::getServerEnvironment(), ...$env],
        );

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start psalm-mcp');
        }

        if (!isset($pipes[0], $pipes[1])) {
            throw new RuntimeException('psalm-mcp has no pipes');
        }

        $this->process = $process;
        $this->stdin = $pipes[0];
        $this->pipes = [1 => $pipes[1]];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function callTool(string $name, array $arguments): string
    {
        $result = $this->request('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        $text = self::string($result, 'content', 0, 'text');
        $this->assertFalse(self::at($result, 'isError'), $text);

        // the separator in paths depends on how Psalm found the file, not only on the system
        return str_replace(['src\\', 'vendor\\'], ['src/', 'vendor/'], $text);
    }

    /**
     * @return list<string>
     */
    private static function readLines(string $path): array
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);

        return $lines;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function callFailingTool(string $name, array $arguments): string
    {
        $result = $this->request('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        $text = self::string($result, 'content', 0, 'text');
        $this->assertTrue(self::at($result, 'isError'), $text);

        return $text;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<array-key, mixed>
     */
    private function request(string $method, array $params = []): array
    {
        $id = ++$this->id;
        $this->send(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params]);

        $response = $this->readResponse();
        $this->assertSame($id, self::at($response, 'id'));
        /** @var mixed $result */
        $result = self::at($response, 'result');
        $this->assertIsArray($result);

        return $result;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function readResponse(): array
    {
        $line = $this->readLine();
        if ($line === null) {
            throw new RuntimeException('psalm-mcp stopped: ' . (string) file_get_contents($this->stderr));
        }

        /** @var mixed $response */
        $response = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($response, $line);

        return $response;
    }

    /**
     * The next line of the output, null once the server closed it
     */
    private function readLine(): ?string
    {
        if (!isset($this->pipes[1])) {
            throw new RuntimeException('psalm-mcp is not running');
        }

        $read = [$this->pipes[1]];
        $write = $except = null;
        if (stream_select($read, $write, $except, self::PROCESS_TIMEOUT) !== 1) {
            throw new RuntimeException('psalm-mcp did not answer: ' . (string) file_get_contents($this->stderr));
        }

        $line = fgets($this->pipes[1]);

        return $line === false ? null : $line;
    }

    private function notify(string $method): void
    {
        $this->send(['jsonrpc' => '2.0', 'method' => $method]);
    }

    /**
     * @param array<string, mixed> $message
     */
    private function send(array $message): void
    {
        if (!is_resource($this->stdin)) {
            throw new RuntimeException('psalm-mcp is not running');
        }

        fwrite($this->stdin, json_encode($message, JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * The environment of this process, without the variables that tell Psalm an agent runs it
     *
     * @return array<string, string>
     */
    private static function getServerEnvironment(): array
    {
        $env = getenv();
        foreach (self::agentEnvVarsToUnset() as $name => $_) {
            unset($env[$name]);
        }

        return $env;
    }

    /**
     * The value under the keys, failing the test if one is missing
     */
    private static function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            /** @var mixed $value */
            $value = $value[$key];
        }

        return $value;
    }

    private static function string(mixed $value, string|int ...$keys): string
    {
        /** @var mixed $value */
        $value = self::at($value, ...$keys);
        self::assertIsString($value);

        return $value;
    }
}
