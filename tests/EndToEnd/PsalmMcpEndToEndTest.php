<?php

declare(strict_types=1);

namespace Psalm\Tests\EndToEnd;

use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Tests\Config\Plugin\FactsPlugin;
use Symfony\Component\Process\Process;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function mkdir;
use function rmdir;
use function str_replace;
use function touch;
use function unlink;

use const PHP_OS_FAMILY;

/**
 * The tools of psalm-mcp, and what they load again after a change
 */
final class PsalmMcpEndToEndTest extends PsalmMcpEndToEndTestCase
{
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
        $greeter = self::$tmpDir . '/src/Greeter.php';
        $greeter_contents = "<?php\nnamespace Acme\\SampleProject;\nfinal class Greeter\n{\n"
            . "    public function name(?User \$user): string\n    {\n        return \$user ? 'a' : 'b';\n    }\n}\n";
        file_put_contents($greeter, $greeter_contents);
        $user = self::$tmpDir . '/src/User.php';
        $user_contents = "<?php\nnamespace Acme\\SampleProject;\nfinal class User {}\n";
        file_put_contents($user, $user_contents);
        $moved = self::$tmpDir . '/src/Model/User.php';
        $arguments = ['symbols' => ['Acme\SampleProject\User'], 'into' => 'Acme\SampleProject\Model'];
        $this->initPsalm();
        $this->startServer();

        $output = $this->callTool('psalm_move', $arguments);
        $this->assertStringContainsString('+    public function name(?Model\User $user): string', $output);
        $this->assertStringContainsString('Nothing is written yet.', $output);
        $this->assertStringEqualsFile($greeter, $greeter_contents);
        $this->assertStringEqualsFile($user, $user_contents);
        $this->assertFileDoesNotExist($moved);

        $output = $this->callTool('psalm_apply', ['change' => '1']);
        $this->assertStringContainsString('The files are written.', $output);
        $this->assertStringEqualsFile($greeter, str_replace('?User', '?Model\User', $greeter_contents));
        $this->assertStringEqualsFile($moved, str_replace('SampleProject;', 'SampleProject\Model;', $user_contents));
        $this->assertFileDoesNotExist($user);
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

    public function testUnusedVariablesTurnedOffInTheConfigAreNotReported(): void
    {
        $this->initPsalmWithoutUnusedVariables();
        $this->startServer();

        $output = $this->callTool('psalm_check', []);
        $this->assertStringContainsString('UnusedClass - src/FileWithErrors.php:3:', $output);
        $this->assertStringContainsString('1 issue found', $output);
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

    private function notify(string $method): void
    {
        $this->send(['jsonrpc' => '2.0', 'method' => $method]);
    }
}
