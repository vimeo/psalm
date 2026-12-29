<?php

declare(strict_types=1);

namespace Psalm\Tests;

use Psalm\Context;
use Psalm\Exception\CodeException;
use Psalm\Internal\Analyzer\ProjectAnalyzer;
use Psalm\Internal\Provider\Providers;
use Psalm\Tests\Internal\Provider\FakeParserCacheProvider;

use function dirname;
use function getcwd;

use const DIRECTORY_SEPARATOR;

/**
 * The code of a library is read in the newest PHP version: the installed release may need a newer version than the
 * oldest one the project supports, which is the one analysed
 */
final class LibraryPhpVersionTest extends TestCase
{
    public function testSyntaxNewerThanTheAnalysedVersion(): void
    {
        $this->analyzeWithLibrary(
            '7.1',
            'enum Level: int { case Low = 1; }

            class Collection {
                public function __construct(private readonly array $items = []) {}

                public function size(): int {
                    $count = fn(): int => count($this->items);

                    return match (true) {
                        $this->items === [] => 0,
                        default => $count(),
                    };
                }
            }',
            'function size(\Lib\Collection $collection): int {
                return $collection->size();
            }',
        );
    }

    public function testNativeTypesNewerThanTheAnalysedVersion(): void
    {
        $this->analyzeWithLibrary(
            '7.1',
            'class Serializer {
                public function serialize(mixed $data, string|null $format = null): string|false {
                    return $format ?? serialize($data);
                }

                public function same(): static {
                    return $this;
                }
            }',
            'function serialize_all(\Lib\Serializer $serializer): string {
                return (string) $serializer->same()->serialize([1], "json");
            }',
        );
    }

    public function testBodyOfATraitNewerThanTheAnalysedVersion(): void
    {
        $this->analyzeWithLibrary(
            '7.1',
            'trait Sized {
                public ?\ReflectionMethod $method = null;

                public function size(int $i): int {
                    $code = (int) $this->method?->getDeclaringClass()->hasMethod($this->method->name);

                    return match (true) {
                        $i > 1 => $i,
                        default => $code,
                    };
                }
            }',
            'final class Collection {
                use \Lib\Sized;
            }

            echo (new Collection())->size(1);',
        );
    }

    public function testSyntaxTheAnalysedVersionLacksIsNotReportedInATrait(): void
    {
        $this->analyzeWithLibrary(
            '7.4',
            '#[\Attribute]
            final class Marker {
                public function __construct(public object $value) {}
            }

            trait Sized {
                public const int MAX = 3;

                public int $min { get => 1; }

                #[Marker(new \stdClass())]
                public function size(string $s, \ArrayObject $o = new \ArrayObject()): int {
                    static $empty = new \ArrayObject();
                    $length = strlen(...);

                    return $length($s) + $o->count() + $empty->count() + new \ArrayObject()->count();
                }
            }',
            'final class Collection {
                use \Lib\Sized;
            }

            echo (new Collection())->size("a");',
        );
    }

    public function testCodeTheAnalysedVersionDoesNotCompileIsNotReportedInATrait(): void
    {
        $this->analyzeWithLibrary(
            '7.4',
            'final class Settings {
                public bool $debug = false;
            }

            const SETTINGS = new Settings();

            interface HasLimit {
                const LIMIT = 3;
            }

            trait Sized {
                #[\Override]
                final public const LIMIT = 3;

                #[\DelayedTargetValidation]
                #[\SensitiveParameter]
                private int $level = 1;

                public function limit(string $name): string {
                    return (string) static::{$name};
                }

                public function level(): int {
                    return $this->level;
                }

                /** @return static */
                public function copy() {
                    return clone($this, []);
                }

                /** @return \Closure(int): string */
                public function replacer(): \Closure {
                    return str_repeat("a", ?);
                }

                public function debug(): void {
                    SETTINGS->debug = true;
                }

                public function __clone(): void {}
            }',
            'final class Collection implements \Lib\HasLimit {
                use \Lib\Sized;
            }

            $collection = (new Collection())->copy();
            $collection->debug();
            echo $collection->limit("LIMIT") . $collection->level() . $collection->replacer()(2);',
        );
    }

    public function testNameReservedInTheNewestVersion(): void
    {
        $this->analyzeWithLibrary(
            '7.4',
            'class Match {
                public function size(): int {
                    return 1;
                }
            }',
            'function size(\Lib\Match $match): int {
                return $match->size();
            }',
        );
    }

    public function testMethodThatDoesNotExistIsStillReported(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('UndefinedMethod');

        $this->analyzeWithLibrary(
            '7.1',
            'class Collection {
                public function size(): int { return match (true) { default => 0 }; }
            }',
            'function count_all(\Lib\Collection $collection): void {
                $collection->count();
            }',
        );
    }

    public function testVendorDirectoryInTheProjectFilesIsReadInTheAnalysedVersion(): void
    {
        $this->expectException(CodeException::class);
        $this->expectExceptionMessage('ParseError');

        $this->analyzeWithLibrary(
            '7.1',
            'class Collection {
                public function __construct(private int $size) {}
            }',
            '',
            '<directory name="vendor" />',
            'vendor' . DIRECTORY_SEPARATOR . 'Lib.php',
        );
    }

    private function analyzeWithLibrary(
        string $php_version,
        string $library,
        string $code,
        string $other_project_files = '',
        string $analyzed_file = 'src' . DIRECTORY_SEPARATOR . 'somefile.php',
    ): void {
        $this->project_analyzer = new ProjectAnalyzer(
            TestConfig::loadFromXML(
                dirname(__DIR__),
                '<?xml version="1.0"?>
                <psalm errorLevel="1">
                    <projectFiles>
                        <directory name="src" />
                        ' . $other_project_files . '
                    </projectFiles>
                </psalm>',
            ),
            new Providers($this->file_provider, new FakeParserCacheProvider()),
        );
        $this->project_analyzer->setPhpVersion($php_version, 'tests');

        $directory = (string) getcwd() . DIRECTORY_SEPARATOR;
        $this->addFile($directory . 'src' . DIRECTORY_SEPARATOR . 'somefile.php', '<?php ' . $code);
        $this->addFile(
            $directory . 'vendor' . DIRECTORY_SEPARATOR . 'Lib.php',
            '<?php namespace Lib; ' . $library,
        );
        $this->analyzeFile($directory . $analyzed_file, new Context());
    }
}
