<?php

declare(strict_types=1);

namespace Psalm\Tests\Cache;

use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use Psalm\Config;
use Psalm\Internal\CacheIdentity;
use Psalm\Tests\TestCase;
use ReflectionClass;
use ReflectionNamedType;
use SimpleXMLElement;
use Symfony\Component\Process\Process;

use function array_diff;
use function array_keys;
use function array_unique;
use function class_exists;
use function dirname;
use function file_put_contents;
use function mkdir;
use function sys_get_temp_dir;
use function uniqid;

use const DIRECTORY_SEPARATOR;
use const PHP_BINARY;

final class CacheIdentityTest extends TestCase
{
    /** One directory for the class, a project directory under it for each test */
    private static string $root;

    private string $project_dir;

    #[Override]
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('psalm-cache-identity-', true);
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

        $this->project_dir = self::$root . DIRECTORY_SEPARATOR . uniqid('', true);
        mkdir($this->project_dir . '/src', 0777, true);
    }

    public function testEverySettingChangesTheHashUnlessThereIsAReason(): void
    {
        $config = $this->newConfig();
        $hash = $config->computeHash();

        $changes = [];
        $names = [];
        foreach ((new ReflectionClass(Config::class))->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $names[] = $property->name;
            $type = $property->getType();
            $this->assertInstanceOf(ReflectionNamedType::class, $type);
            /** @var mixed $value */
            $value = $property->getValue($config);
            $property->setValue($config, self::getOtherValue($type->getName(), $value));
            if ($config->computeHash() !== $hash) {
                $changes[] = $property->name;
            }
            $property->setValue($config, $value);
        }

        $this->assertSame($hash, $config->computeHash());
        $this->assertSame([], array_diff(array_keys(CacheIdentity::NOT_IDENTITY), $names));

        $components = array_diff($names, array_keys(CacheIdentity::NOT_IDENTITY));
        $this->assertSame([], array_diff($components, $changes));
        // these two are the components php and psalm.xml
        $this->assertSame(['analysis_php_version', 'hash'], [...array_diff($changes, $components)]);
    }

    public function testTwoLoadsOfAConfigHaveTheSameHash(): void
    {
        $root = dirname(__DIR__, 2);

        $this->assertSame(
            Config::loadFromXMLFile($root . '/psalm.xml.dist', $root)->computeHash(),
            Config::loadFromXMLFile($root . '/psalm.xml.dist', $root)->computeHash(),
        );
    }

    /** In a process that only has the autoloader, without the constants the entry points of Psalm define */
    public function testAnotherVersionOfPsalmHasAnotherHash(): void
    {
        $code = <<<'PHP'
            require $argv[1] . '/vendor/autoload.php';
            if ($argv[2] !== '') {
                (new ReflectionProperty(Psalm\Internal\VersionUtils::class, 'versions'))
                    ->setValue(null, ['vimeo/psalm' => $argv[2], 'nikic/php-parser' => '5']);
            }
            echo Psalm\Config::loadFromXML($argv[3], '<psalm><projectFiles/></psalm>')->computeHash();
            PHP;

        $hashes = [];
        foreach (['', '7.0.0', '7.0.1'] as $version) {
            $process = new Process(
                [PHP_BINARY, '-r', $code, '--', dirname(__DIR__, 2), $version, $this->project_dir],
            );
            $hashes[] = $process->mustRun()->getOutput();
        }

        $this->assertNotContains('', $hashes);
        $this->assertSame($hashes, array_unique($hashes));
    }

    public function testOtherXmlHasAnotherHash(): void
    {
        $this->assertNotSame(
            $this->newConfig('<ignoreFiles><directory name="src"/></ignoreFiles>')->computeHash(),
            $this->newConfig()->computeHash(),
        );
    }

    public function testAFileAFilterFindsKeepsTheHash(): void
    {
        $elements = '<issueHandlers><MixedAssignment><errorLevel type="info"><file name="src/*.php"/></errorLevel>'
            . '</MixedAssignment></issueHandlers>';
        file_put_contents($this->project_dir . '/src/a.php', "<?php\n");
        $before = $this->newConfig('', $elements)->computeHash();
        file_put_contents($this->project_dir . '/src/b.php', "<?php\n");

        $this->assertSame($before, $this->newConfig('', $elements)->computeHash());
    }

    public function testEveryElementOfThePluginConfigChangesTheHash(): void
    {
        $hashes = [];
        foreach (['<b/>', '<b name="b"/>'] as $second) {
            $config = $this->newConfig();
            $config->addPluginClass('Acme\Plugin', (new SimpleXMLElement("<pluginClass><a/>$second</pluginClass>"))
                ->children());
            $hashes[] = $config->computeHash();
        }

        $this->assertNotSame($hashes[0], $hashes[1]);
    }

    public function testNamesTheSettingsThatChangedAfterTheCachesWereOpened(): void
    {
        $config = $this->newConfig();
        $components = CacheIdentity::ofStorages($config, '');
        $this->assertSame([], CacheIdentity::getChangedSettings($components, $config));

        $config->level = 5;
        $config->hide_external_errors = true;

        $this->assertSame(['config.level'], CacheIdentity::getChangedSettings($components, $config));
        // a cache in memory has no components
        $this->assertSame([], CacheIdentity::getChangedSettings([], $config));
    }

    /**
     * @param list<array<string, string>> $others
     */
    #[DataProvider('provideOtherCaches')]
    public function testDescribesHowTheClosestCacheDiffers(array $others, ?string $expected): void
    {
        $components = [
            'psalm' => '7.0.0',
            'php' => '7.4',
            'config.level' => '3',
            'plugins' => '29274306f6f8bba9fe8f898ab3dc79e3',
        ];

        $this->assertSame($expected, CacheIdentity::describeClosest($components, $others));
    }

    /**
     * @return iterable<string, array{list<array<string, string>>, ?string}>
     * @psalm-pure
     */
    public static function provideOtherCaches(): iterable
    {
        $plugins = '29274306f6f8bba9fe8f898ab3dc79e3';
        $other_plugins = '58addb58f4ae8bcc88db07d8cfea5f55';

        yield 'none' => [[], null];
        yield 'values are shown where they are readable' => [
            [['psalm' => '7.0.0', 'php' => '8.0', 'config.level' => '1', 'plugins' => $other_plugins]],
            'php (8.0, this run 7.4), config.level (1, this run 3), plugins',
        ];
        yield 'the fewest differences' => [
            [
                ['psalm' => '7.0.0', 'php' => '8.0', 'config.level' => '1', 'plugins' => $plugins],
                ['psalm' => '7.0.0', 'php' => '7.4', 'config.level' => '2', 'plugins' => $plugins],
            ],
            'config.level (2, this run 3)',
        ];
        yield 'the first of the equally close ones' => [
            [
                ['psalm' => '7.0.0', 'php' => '8.1', 'config.level' => '3', 'plugins' => $plugins],
                ['psalm' => '7.0.0', 'php' => '7.4', 'config.level' => '2', 'plugins' => $plugins],
            ],
            'php (8.1, this run 7.4)',
        ];
        yield 'another version of Psalm, whose files differ too' => [
            [['psalm' => '7.0.1', 'php' => '7.4', 'config.level' => '3', 'plugins' => $other_plugins]],
            'psalm (7.0.1, this run 7.0.0)',
        ];
        yield 'a value with a line break is only named' => [
            [['psalm' => '7.0.0', 'php' => '7.4', 'config.level' => "'a\nb'", 'plugins' => $plugins]],
            'config.level',
        ];
        yield 'components that only one of them has' => [
            [['psalm' => '7.0.0', 'php' => '7.4', 'config.gone' => 'true', 'plugins' => $plugins]],
            'config.level, config.gone',
        ];
    }

    private static function getOtherValue(string $type, mixed $value): mixed
    {
        if (class_exists($type)) {
            return (new ReflectionClass($type))->newInstanceWithoutConstructor();
        }

        return match ($type) {
            'bool' => $value !== true,
            'int' => (int) $value + 1,
            'float' => (float) $value + 1.0,
            'string' => (string) $value . '1',
            'array' => [...(array) $value, 'other' => 'value'],
        };
    }

    private function newConfig(string $in_project_files = '', string $elements = ''): Config
    {
        return Config::loadFromXML(
            $this->project_dir,
            <<<XML
                <?xml version="1.0"?>
                <psalm>
                    <projectFiles>
                        <directory name="src" />
                        $in_project_files
                    </projectFiles>
                    $elements
                </psalm>
                XML,
        );
    }
}
